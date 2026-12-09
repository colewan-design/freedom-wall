<?php

namespace App\Services\Forum;

use App\Models\MobileDevice;
use App\Models\Thread;
use App\Models\ThreadReply;
use App\Models\ThreadReplyVote;
use App\Models\ThreadReport;
use App\Services\ContentFilterService;
use App\Services\ForumVisitor;
use App\Services\IpHasher;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/**
 * The community forum's rules, shared by the website and the app: what a
 * thread list holds, how a reply tree is assembled, where a reply lands, how a
 * vote toggles, and the filter every title, body and reply passes.
 */
class Forum
{
    public const LIST_LIMIT = 20;

    private const VIEWED_SESSION_KEY = 'thread_viewed';

    /** How long a phone's view of a thread is remembered before it counts again. */
    private const DEVICE_VIEW_DAYS = 30;

    public function __construct(
        private readonly ContentFilterService $contentFilter,
        private readonly IpHasher $ipHasher,
    ) {}

    /** @return list<array<string, mixed>> recently active threads, optionally one topic's */
    public function threadList(?string $topic = null, int $limit = self::LIST_LIMIT): array
    {
        return Thread::query()
            ->visible()
            ->when(filled($topic), fn ($query) => $query->where('topic', $topic))
            ->withCount(['replies as reply_count' => fn ($query) => $query->visible()])
            ->recentlyActive()
            ->limit($limit)
            ->get(['id', 'title', 'topic', 'views_count', 'last_activity_at'])
            ->map(fn (Thread $thread) => [
                'id' => $thread->id,
                'title' => $thread->title,
                'topic' => $thread->topic,
                'views_count' => $thread->views_count,
                'reply_count' => $thread->reply_count,
                'last_activity_at' => $thread->last_activity_at,
            ])
            ->all();
    }

    /** @return array{total_threads: int, total_replies: int} */
    public function stats(): array
    {
        return [
            'total_threads' => Thread::query()->visible()->count(),
            'total_replies' => ThreadReply::query()->visible()->count(),
        ];
    }

    /**
     * @param  list<string>  $mutedTokens  authors this reader has muted
     * @return array<string, mixed>
     */
    public function detail(Thread $thread, string $token, array $mutedTokens = []): array
    {
        return [
            'id' => $thread->id,
            'title' => $thread->title,
            'body' => $thread->body,
            'topic' => $thread->topic,
            'created_at' => $thread->created_at,
            'views_count' => (int) $thread->views_count,
            'reply_count' => $thread->replies()->visible()->count(),
            'is_yours' => $thread->author_token === $token,
            'replies' => $this->replyTree($thread, $token, $mutedTokens),
        ];
    }

    /**
     * The whole conversation, nested. A thread is small enough to load in one
     * query and assemble in memory — cheaper and simpler than a recursive
     * query, and the indent cap keeps the recursion three deep.
     *
     * Taken-down replies are loaded along with the rest rather than filtered
     * out in SQL. Dropping one here would orphan every reply underneath it,
     * and those answers would vanish from the page while still sitting in the
     * database — so a hidden reply that still has a conversation under it
     * stays as a marker, with its text and its author left behind. A reply by
     * someone this reader muted is treated the same way.
     *
     * @param  list<string>  $mutedTokens
     * @return list<array<string, mixed>>
     */
    public function replyTree(Thread $thread, string $token, array $mutedTokens = []): array
    {
        $rows = $thread->replies()
            ->withSum('votes as score', 'value')
            ->orderBy('id')
            ->get();

        if ($rows->isEmpty()) {
            return [];
        }

        $myVotes = ThreadReplyVote::query()
            ->where('voter_token', $token)
            ->whereIn('thread_reply_id', $rows->pluck('id'))
            ->pluck('value', 'thread_reply_id');

        // Grouped on 0 rather than null: a null grouping key comes back as ''
        // from Collection::groupBy, which is a sharp edge worth stepping around.
        $byParent = $rows->groupBy(fn (ThreadReply $reply) => $reply->parent_id ?? 0);

        $build = function (int $parentId) use (&$build, $byParent, $myVotes, $token, $mutedTokens): array {
            $nodes = [];

            foreach ($byParent->get($parentId, new Collection) as $reply) {
                $children = $build($reply->id);
                $removed = ! $reply->isVisible() || in_array($reply->author_token, $mutedTokens, true);

                // A marker earns its place only while something is still
                // hanging off it. A taken-down reply with nothing underneath
                // goes entirely.
                if ($removed && $children === []) {
                    continue;
                }

                $nodes[] = [
                    'id' => $reply->id,
                    'parent_id' => $reply->parent_id,
                    'depth' => $reply->depth,
                    'removed' => $removed,
                    'body' => $removed ? null : $reply->body,
                    'created_at' => $reply->created_at,
                    'score' => $removed ? 0 : (int) ($reply->score ?? 0),
                    'your_vote' => $removed ? 0 : (int) ($myVotes[$reply->id] ?? 0),
                    'is_yours' => ! $removed && $reply->author_token === $token,
                    'children' => $children,
                ];
            }

            return $nodes;
        };

        return $build(0);
    }

    public function start(string $title, string $body, string $topic, string $token, ?string $ip): Thread
    {
        $title = trim($title);
        $body = trim($body);

        // The title is what the sidebar and the trending list render, so it has
        // to clear the filter on its own — not just as part of the body.
        if ($this->contentFilter->containsBlockedContent($title)) {
            throw ValidationException::withMessages([
                'title' => 'Your title contains content that is not allowed.',
            ]);
        }

        if ($this->contentFilter->containsBlockedContent($body)) {
            throw ValidationException::withMessages([
                'body' => 'Your thread contains content that is not allowed.',
            ]);
        }

        return Thread::create([
            'title' => $title,
            'body' => $body,
            'topic' => $topic,
            'author_token' => $token,
            'ip_hash' => $this->ipHasher->hash((string) $ip),
            'last_activity_at' => now(),
        ]);
    }

    public function reply(Thread $thread, string $body, mixed $requestedParentId, string $token, ?string $ip): ThreadReply
    {
        $body = trim($body);

        if ($this->contentFilter->containsBlockedContent($body)) {
            throw ValidationException::withMessages([
                'body' => 'Your reply contains content that is not allowed.',
            ]);
        }

        [$parentId, $depth] = $this->placeReply($thread, $requestedParentId);

        $reply = new ThreadReply([
            'thread_id' => $thread->id,
            'parent_id' => $parentId,
            'depth' => $depth,
            'body' => $body,
            'author_token' => $token,
            'ip_hash' => $this->ipHasher->hash((string) $ip),
        ]);

        // The column defaults to the insert time, but the model never reads it
        // back. Set it here so the author's copy carries its time.
        $reply->created_at = now();
        $reply->save();

        $thread->touchActivity();

        return $reply;
    }

    /** @return array<string, mixed> a reply its author just wrote, as a tree node */
    public static function newReplyNode(ThreadReply $reply): array
    {
        return [
            'id' => $reply->id,
            'parent_id' => $reply->parent_id,
            'depth' => $reply->depth,
            'removed' => false,
            'body' => $reply->body,
            'created_at' => $reply->created_at,
            'score' => 0,
            'your_vote' => 0,
            'is_yours' => true,
            'children' => [],
        ];
    }

    /**
     * Pressing the arrow already lit takes the vote back; pressing the other
     * one flips it.
     *
     * @return array{score: int, your_vote: int}
     */
    public function vote(ThreadReply $reply, int $value, string $token): array
    {
        $existing = ThreadReplyVote::query()
            ->where('thread_reply_id', $reply->id)
            ->where('voter_token', $token)
            ->first();

        if ($existing && $existing->value === $value) {
            $existing->delete();
            $yours = 0;
        } else {
            ThreadReplyVote::updateOrCreate(
                ['thread_reply_id' => $reply->id, 'voter_token' => $token],
                ['value' => $value],
            );
            $yours = $value;
        }

        return [
            'score' => (int) $reply->votes()->sum('value'),
            'your_vote' => $yours,
        ];
    }

    /**
     * One open report per visitor per target: a second press is the same
     * person, and a queue full of duplicates hides the real ones.
     */
    public function report(int $threadId, ?int $replyId, string $reason, string $token, ?string $ip): ThreadReport
    {
        $existing = ThreadReport::query()
            ->open()
            ->where('reporter_token', $token)
            ->where('thread_id', $threadId)
            ->when($replyId === null,
                fn ($query) => $query->whereNull('thread_reply_id'),
                fn ($query) => $query->where('thread_reply_id', $replyId),
            )
            ->first();

        return $existing ?? ThreadReport::create([
            'thread_id' => $threadId,
            'thread_reply_id' => $replyId,
            'reason' => $reason,
            'reporter_token' => $token,
            'ip_hash' => $this->ipHasher->hash((string) $ip),
        ]);
    }

    /**
     * Views count once per visitor per thread: once per session on the
     * website, once a month per phone in the app. Without accounts there is
     * nothing better to dedupe on, and a raw hit counter would just measure
     * how often someone refreshed.
     */
    public function recordView(Request $request, Thread $thread): void
    {
        if (MobileDevice::current($request)) {
            $key = 'thread-view:'.ForumVisitor::token($request).':'.$thread->id;

            if (Cache::add($key, true, now()->addDays(self::DEVICE_VIEW_DAYS))) {
                $thread->increment('views_count');
            }

            return;
        }

        $seen = (array) $request->session()->get(self::VIEWED_SESSION_KEY, []);

        if (in_array($thread->id, $seen, true)) {
            return;
        }

        $thread->increment('views_count');
        $request->session()->put(self::VIEWED_SESSION_KEY, [...$seen, $thread->id]);
    }

    /**
     * Where a reply lands. Answering something already at the indent cap makes
     * the new reply a sibling of it rather than a fourth level, so the
     * conversation continues instead of erroring out.
     *
     * @return array{0: ?int, 1: int}
     */
    private function placeReply(Thread $thread, mixed $requestedParentId): array
    {
        if (blank($requestedParentId)) {
            return [null, 0];
        }

        $parent = $thread->replies()->visible()->find((int) $requestedParentId);

        if (! $parent) {
            return [null, 0];
        }

        if ($parent->depth >= ThreadReply::MAX_DEPTH) {
            return [$parent->parent_id, $parent->depth];
        }

        return [$parent->id, $parent->depth + 1];
    }
}
