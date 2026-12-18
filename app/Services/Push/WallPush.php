<?php

namespace App\Services\Push;

use App\Models\AppRelease;
use App\Models\Submission;
use App\Models\WallPushDigest;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * What the Android app hears by push, and on which topic.
 *
 *  - `post-{receipt hash}`: "your post is live", for the one phone that sent
 *    the post and switched on "Tell me when it's live". The phone subscribes
 *    with the hash of the receipt it already holds; the server sends to the
 *    hash it already stores. No token or device id is involved.
 *  - `wall`: "new posts on the wall", batched (see sendWallDigest).
 *  - `updates-stable` / `updates-beta`: a new build is out. Beta phones listen
 *    on both, as /app/latest offers them stable builds too.
 *
 * Every message is data-only, so the app decides what to show: a phone
 * already on the new build stays quiet, and the lock screen never shows a
 * post's text.
 */
class WallPush
{
    public const TOPIC_WALL = 'wall';

    /** A phone offline longer than this gets the wall's news from the wall itself. */
    private const WALL_TTL_SECONDS = 6 * 3600;

    /** The app's 15-minute receipt check covers anything later. */
    private const POST_LIVE_TTL_SECONDS = 24 * 3600;

    private const RELEASE_TTL_SECONDS = 7 * 24 * 3600;

    /** Enough for the phone to drop its own posts from the count; FCM caps a message at 4 KB. */
    private const MAX_DIGEST_IDS = 50;

    private const EXCERPT_LENGTH = 120;

    private const DIGEST_LOCK = 'push:wall-digest';

    public function __construct(private readonly FcmClient $fcm) {}

    public function enabled(): bool
    {
        return $this->fcm->enabled();
    }

    public static function postTopic(string $receiptHash): string
    {
        return 'post-'.$receiptHash;
    }

    public static function updatesTopic(string $channel): string
    {
        return 'updates-'.$channel;
    }

    /**
     * "Your post is live" for each approved post that came from the app.
     * Sent to every app post's topic: the server can't know which phones
     * asked, which is the point. A topic nobody joined costs one request.
     *
     * @param  iterable<Submission>  $submissions
     * @return int how many were sent
     */
    public function postsWentLive(iterable $submissions): int
    {
        if (! $this->enabled()) {
            return 0;
        }

        $sent = 0;
        foreach ($submissions as $submission) {
            if ($submission->status !== 'approved' || ! is_string($submission->receipt_hash) || $submission->receipt_hash === '') {
                continue;
            }

            // The hash is the topic name already; repeating it lets the phone
            // match its receipt without parsing the sender field.
            $ok = $this->fcm->sendToTopic(self::postTopic($submission->receipt_hash), [
                'type' => 'post_live',
                'receipt_hash' => $submission->receipt_hash,
                'post_id' => $submission->id,
            ], [
                'priority' => 'high',
                'ttl' => self::POST_LIVE_TTL_SECONDS,
            ]);

            // Unreachable or refused once means the same for the rest of an
            // approve-all; the phones' own check picks these up instead.
            if (! $ok) {
                break;
            }
            $sent++;
        }

        return $sent;
    }

    /**
     * One "new posts on the wall" message for everything approved since the
     * last one. An approval sends it straight away (AnnounceNewPosts, with
     * $settle off: its own approval has committed by then). The scheduler
     * also runs it every minute as the fallback, leaving posts younger than
     * `mobile.push.wall_settle_seconds` for the next run, so an approve-all
     * still committing isn't half announced.
     *
     * The first run after this ships only records where to start, so the
     * wall's history isn't announced.
     *
     * @return string what happened, for the scheduler's log
     */
    public function sendWallDigest(bool $settle = true): string
    {
        if (! $this->enabled()) {
            return 'Push is not configured.';
        }

        // An approval and the scheduler can get here together. One at a time,
        // or both would announce the same posts.
        try {
            return Cache::lock(self::DIGEST_LOCK, 60)->block(20, fn () => $this->digestUntil(
                $settle ? now()->subSeconds((int) config('mobile.push.wall_settle_seconds', 60)) : now()
            ));
        } catch (LockTimeoutException) {
            return 'Busy; the next run picks these up.';
        }
    }

    private function digestUntil(CarbonInterface $cutoff): string
    {
        $last = WallPushDigest::query()->latest('id')->first();

        if ($last === null) {
            WallPushDigest::query()->create(['covered_until' => $cutoff, 'post_count' => 0]);

            return 'Started; posts approved from now on will be announced.';
        }

        $posts = Submission::query()
            ->approved()
            ->where('reviewed_at', '>', $last->covered_until)
            ->where('reviewed_at', '<=', $cutoff)
            ->orderByDesc('reviewed_at')
            ->orderByDesc('id')
            ->get(['id', 'content', 'reviewed_at']);

        if ($posts->isEmpty()) {
            return 'Nothing new.';
        }

        $newest = $posts->first();
        $sent = $this->fcm->sendToTopic(self::TOPIC_WALL, [
            'type' => 'wall_posts',
            'count' => $posts->count(),
            'post_id' => $newest->id,
            'post_ids' => $posts->take(self::MAX_DIGEST_IDS)->pluck('id')->implode(','),
            'tags' => $this->topTags($posts)->implode(','),
            'excerpt' => self::excerpt((string) $newest->content),
        ], [
            // Normal priority waits for an idle phone's next maintenance
            // window, which can be an hour; high arrives now.
            'priority' => 'high',
            'ttl' => self::WALL_TTL_SECONDS,
            // A phone that was off gets the newest digest, not a backlog.
            'collapse_key' => 'wall',
        ]);

        if (! $sent) {
            // Not recorded, so the next run tries the same posts again.
            return 'Send failed; will retry.';
        }

        WallPushDigest::query()->create(['covered_until' => $cutoff, 'post_count' => $posts->count()]);

        return "Announced {$posts->count()} new post(s).";
    }

    /** Tells phones on the release's channel that it's out. They check /app/latest themselves before offering it. */
    public function announceRelease(AppRelease $release): bool
    {
        if (! $this->enabled()) {
            return false;
        }

        return $this->fcm->sendToTopic(self::updatesTopic($release->channel), [
            'type' => 'app_update',
            'version_code' => $release->version_code,
            'version_name' => $release->version_name,
            'channel' => $release->channel,
        ], [
            // High, or an idle phone hears about the build long after it's out.
            'priority' => 'high',
            'ttl' => self::RELEASE_TTL_SECONDS,
            'collapse_key' => 'app_update',
        ]);
    }

    /** Asks FCM to check a message without delivering it: proves the credentials work. */
    public function check(): bool
    {
        return $this->fcm->sendToTopic(self::TOPIC_WALL, ['type' => 'check'], [], validateOnly: true);
    }

    /** The post's opening words on one line, without the hashtag the wall adds at the end. */
    public static function excerpt(string $content): string
    {
        $text = preg_replace('/\s*#[\p{L}\p{N}_-]{1,32}\s*$/u', '', $content) ?? $content;
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);

        return Str::limit($text, self::EXCERPT_LENGTH, '…');
    }

    /** The trailing hashtag, lower-cased, or null if a moderator's edit removed it. */
    public static function hashtag(string $content): ?string
    {
        return preg_match('/#([\p{L}\p{N}_-]{1,32})\s*$/u', $content, $matches) === 1
            ? mb_strtolower($matches[1])
            : null;
    }

    /**
     * The batch's most used hashtags, at most three.
     *
     * @param  Collection<int, Submission>  $posts
     * @return Collection<int, string>
     */
    private function topTags(Collection $posts): Collection
    {
        return $posts
            ->map(fn (Submission $post) => self::hashtag((string) $post->content))
            ->filter()
            ->countBy()
            ->sortDesc()
            ->keys()
            ->take(3)
            ->values();
    }
}
