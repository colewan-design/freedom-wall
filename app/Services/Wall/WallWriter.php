<?php

namespace App\Services\Wall;

use App\Jobs\SendModeratorAlerts;
use App\Models\AuthorMute;
use App\Models\Submission;
use App\Models\SubmissionComment;
use App\Models\SubmissionCommentReport;
use App\Models\SubmissionCommentVote;
use App\Models\SubmissionReport;
use App\Models\SubmissionVote;
use App\Rules\MediaAttachment;
use App\Services\ContentFilterService;
use App\Services\ContentRisk;
use App\Services\ContentRiskService;
use App\Services\IpHasher;
use App\Services\Media\MetadataScrubber;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Everything that writes to the wall: posting, voting, commenting, reporting
 * and muting. The website and the app both come through here, so the app can
 * never become the way around the filter, the risk check or the vote rules.
 *
 * What differs between them stays in the controllers: the website checks
 * Turnstile on every post, the app checked it once when the phone registered.
 */
class WallWriter
{
    public function __construct(
        private readonly ContentFilterService $contentFilter,
        private readonly ContentRiskService $contentRisk,
        private readonly IpHasher $ipHasher,
        private readonly MetadataScrubber $scrubber,
    ) {}

    public function assertPostAllowed(string $content): void
    {
        if ($this->contentFilter->containsBlockedContent(trim($content))) {
            throw ValidationException::withMessages([
                'content' => 'Your submission contains content that is not allowed.',
            ]);
        }
    }

    /**
     * Files a post for review. It goes into the same pending queue whichever
     * door it came through; the risk score only decides where in the queue a
     * moderator meets it.
     *
     * @param  array<int, UploadedFile>  $files
     * @return array{0: Submission, 1: ContentRisk}
     */
    public function submit(string $content, string $category, array $files, ?string $ip, ?string $receiptHash = null): array
    {
        $this->assertPostAllowed($content);

        $content = self::withCategoryHashtag(trim($content), $category);

        $mediaUrls = [];
        foreach ($files as $file) {
            $filename = Str::uuid().'.'.MediaAttachment::extensionFor($file);
            $path = $file->storeAs('uploads', $filename, 'public');
            // Before anyone can fetch it: a photo's GPS position would give the poster away.
            $this->scrubber->scrub(Storage::disk('public')->path($path));
            $mediaUrls[] = Storage::disk('public')->url($path);
        }

        $risk = $this->contentRisk->assess($content);

        $submission = Submission::create([
            'content' => $content,
            'image_url' => $mediaUrls[0] ?? null,
            'images' => $mediaUrls ?: null,
            'ip_hash' => $this->ipHasher->hash((string) $ip),
            'risk_score' => $risk->score,
            'risk_flags' => $risk->isClean() ? null : $risk->flags,
            'risk_checked_at' => now(),
            'receipt_hash' => $receiptHash,
        ]);

        // Self-harm and high-risk posts reach a moderator's phone at once,
        // instead of waiting for someone to open the dashboard.
        if (SendModeratorAlerts::warranted($risk)) {
            SendModeratorAlerts::dispatchAfterResponse($submission->id);
        }

        return [$submission, $risk];
    }

    /**
     * One vote per visitor per post, up or down. Pressing the arrow already
     * lit takes the vote back, and pressing the other one flips it — either
     * way the visitor still owns a single row, so no amount of pressing moves
     * a post's score by more than one.
     *
     * @return array{score: int, upvotes: int, downvotes: int, your_vote: int}
     */
    public function votePost(Submission $submission, int $value, string $token): array
    {
        $existing = SubmissionVote::query()
            ->where('submission_id', $submission->id)
            ->where('voter_token', $token)
            ->first();

        if ($existing && $existing->value === $value) {
            $existing->delete();
            $yours = 0;
        } else {
            SubmissionVote::updateOrCreate(
                ['submission_id' => $submission->id, 'voter_token' => $token],
                ['value' => $value],
            );
            $yours = $value;
        }

        $tally = $submission->votes()->toBase()
            ->selectRaw('COALESCE(SUM(value), 0) as score')
            ->selectRaw('COALESCE(SUM(CASE WHEN value = 1 THEN 1 ELSE 0 END), 0) as upvotes')
            ->selectRaw('COALESCE(SUM(CASE WHEN value = -1 THEN 1 ELSE 0 END), 0) as downvotes')
            ->first();

        return [
            'score' => (int) $tally->score,
            'upvotes' => (int) $tally->upvotes,
            'downvotes' => (int) $tally->downvotes,
            'your_vote' => $yours,
        ];
    }

    /**
     * A comment goes live as it is written, the same as a forum reply. The
     * exception is one the risk check is worried about — contact details, or
     * anything it scores high — which is held back and filed straight into the
     * moderators' queue instead.
     *
     * @return array{comment: SubmissionComment, held: bool, risk: ContentRisk}
     */
    public function comment(Submission $submission, string $body, mixed $requestedParentId, string $token, ?string $ip): array
    {
        if ($this->contentFilter->containsBlockedContent($body)) {
            throw ValidationException::withMessages([
                'body' => 'Your comment contains content that is not allowed.',
            ]);
        }

        [$parentId, $depth] = $this->placeComment($submission, $requestedParentId);

        $risk = $this->contentRisk->assess($body);
        $held = $risk->has('contact_details') || $risk->level() === 'high';
        $ipHash = $this->ipHasher->hash((string) $ip);

        $comment = new SubmissionComment([
            'submission_id' => $submission->id,
            'parent_id' => $parentId,
            'depth' => $depth,
            'body' => $body,
            'status' => $held ? 'held' : 'visible',
            'author_token' => $token,
            'ip_hash' => $ipHash,
        ]);

        // The column defaults to the insert time, but the model never reads
        // that back — set it here or the response says the comment was
        // written in 1970.
        $comment->created_at = now();
        $comment->save();

        // A held comment is invisible to everyone but its author, so unless it
        // lands in the queue on its own nobody would ever know to look at it.
        if ($held) {
            SubmissionCommentReport::create([
                'submission_comment_id' => $comment->id,
                'reason' => SubmissionCommentReport::AUTO_HELD,
                'reporter_token' => 'system',
                'ip_hash' => $ipHash,
            ]);
        }

        return ['comment' => $comment, 'held' => $held, 'risk' => $risk];
    }

    /** @return array<string, mixed> a comment its author just wrote, as a tree node */
    public static function newCommentNode(SubmissionComment $comment, bool $held): array
    {
        return [
            'id' => $comment->id,
            'parent_id' => $comment->parent_id,
            'depth' => $comment->depth,
            'removed' => false,
            'held' => $held,
            'body' => $comment->body,
            'created_at' => $comment->created_at,
            'score' => 0,
            'your_vote' => 0,
            'is_yours' => true,
            'children' => [],
        ];
    }

    /**
     * The same resources the wall shows after a post that reads as someone in
     * trouble. A comment is no less a cry for help.
     *
     * @return array{message: string, lines: list<string>}|null
     */
    public static function commentSupport(ContentRisk $risk): ?array
    {
        return $risk->has('self_harm') ? [
            'message' => 'Before you go — if any of that was heavier than it looked, these people are awake and will talk to you.',
            'lines' => config('moderation.support.lines', []),
        ] : null;
    }

    /** @return array{score: int, your_vote: int} */
    public function voteComment(SubmissionComment $comment, int $value, string $token): array
    {
        $existing = SubmissionCommentVote::query()
            ->where('submission_comment_id', $comment->id)
            ->where('voter_token', $token)
            ->first();

        if ($existing && $existing->value === $value) {
            $existing->delete();
            $yours = 0;
        } else {
            SubmissionCommentVote::updateOrCreate(
                ['submission_comment_id' => $comment->id, 'voter_token' => $token],
                ['value' => $value],
            );
            $yours = $value;
        }

        return [
            'score' => (int) $comment->votes()->sum('value'),
            'your_vote' => $yours,
        ];
    }

    /**
     * One open report per visitor per comment: a second press is the same
     * person, and a queue full of duplicates hides the real ones.
     */
    public function reportComment(SubmissionComment $comment, string $reason, string $token, ?string $ip): SubmissionCommentReport
    {
        return SubmissionCommentReport::query()
            ->open()
            ->where('submission_comment_id', $comment->id)
            ->where('reporter_token', $token)
            ->first()
            ?? SubmissionCommentReport::create([
                'submission_comment_id' => $comment->id,
                'reason' => $reason,
                'reporter_token' => $token,
                'ip_hash' => $this->ipHasher->hash((string) $ip),
            ]);
    }

    /** The same one-open-report rule, for a whole post. */
    public function reportPost(Submission $submission, string $reason, string $token, ?string $ip): SubmissionReport
    {
        return SubmissionReport::query()
            ->open()
            ->where('submission_id', $submission->id)
            ->where('reporter_token', $token)
            ->first()
            ?? SubmissionReport::create([
                'submission_id' => $submission->id,
                'reason' => $reason,
                'reporter_token' => $token,
                'ip_hash' => $this->ipHasher->hash((string) $ip),
            ]);
    }

    /**
     * Stops showing this comment's author to the reader. Nobody can mute
     * themselves, and muting twice changes nothing.
     */
    public function muteAuthorOf(SubmissionComment $comment, string $muterToken): bool
    {
        if ($comment->author_token === $muterToken) {
            return false;
        }

        AuthorMute::firstOrCreate([
            'muter_token' => $muterToken,
            'author_token' => $comment->author_token,
        ]);

        return true;
    }

    /** A comment can be voted on, reported or muted only while anyone can see it. */
    public static function isLive(SubmissionComment $comment): bool
    {
        return $comment->isVisible() && $comment->submission()->where('status', 'approved')->exists();
    }

    /**
     * Stamp the chosen category hashtag onto the end of the post. Posts that
     * already end with it (a resubmit, or someone who typed it themselves) are
     * left alone so the tag never doubles up.
     */
    public static function withCategoryHashtag(string $content, string $category): string
    {
        $hashtag = '#'.$category;
        $content = rtrim($content);

        if (preg_match('/(^|\s)'.preg_quote($hashtag, '/').'\s*$/i', $content) === 1) {
            return $content;
        }

        return $content === '' ? $hashtag : $content."\n\n".$hashtag;
    }

    /**
     * Where a comment lands. Answering one already at the indent cap makes the
     * new comment its sibling rather than a level deeper, so the conversation
     * carries on instead of erroring out. A parent that is gone, held, or on a
     * different post drops the reply to the top level.
     *
     * @return array{0: ?int, 1: int}
     */
    private function placeComment(Submission $submission, mixed $requestedParentId): array
    {
        if (blank($requestedParentId)) {
            return [null, 0];
        }

        $parent = $submission->comments()->visible()->find((int) $requestedParentId);

        if (! $parent) {
            return [null, 0];
        }

        if ($parent->depth >= SubmissionComment::MAX_DEPTH) {
            return [$parent->parent_id, $parent->depth];
        }

        return [$parent->id, $parent->depth + 1];
    }
}
