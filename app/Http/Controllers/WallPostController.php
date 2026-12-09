<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreSubmissionCommentRequest;
use App\Models\Submission;
use App\Models\SubmissionComment;
use App\Models\SubmissionCommentReport;
use App\Models\SubmissionCommentVote;
use App\Models\SubmissionVote;
use App\Services\ContentFilterService;
use App\Services\ContentRiskService;
use App\Services\IpHasher;
use App\Services\WallVisitor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * One wall post on its own page, with the conversation under it.
 *
 * The post went through the approval queue; its comments do not. They go live
 * as they are written, the same as replies in the forum, and readers report
 * what should come down. The exception is a comment the risk check is
 * worried about — contact details, or anything it scores high — which is held
 * back and filed straight into the moderators' queue instead.
 */
class WallPostController extends Controller
{
    private const MORE_POSTS_LIMIT = 5;

    public function show(Request $request, Submission $submission): Response
    {
        abort_unless($submission->status === 'approved', 404);

        $token = WallVisitor::token($request);

        $post = Submission::query()
            ->whereKey($submission->id)
            ->select(['id', 'content', 'image_url', 'images', 'reviewed_at'])
            ->withSum('votes as score', 'value')
            ->withCount([
                'votes as upvotes' => fn ($votes) => $votes->where('value', 1),
                'votes as downvotes' => fn ($votes) => $votes->where('value', -1),
                'comments as comment_count' => fn ($comments) => $comments->visible(),
            ])
            ->firstOrFail();

        $post->score = (int) ($post->score ?? 0);
        $post->your_vote = (int) SubmissionVote::query()
            ->where('submission_id', $post->id)
            ->where('voter_token', $token)
            ->value('value');

        return Inertia::render('WallPost', [
            'post' => $post,
            'comments' => $this->commentTree($submission, $token),
            'morePosts' => $this->morePosts($submission),
            'reportReasons' => SubmissionCommentReport::REASONS,
            'maxCommentLength' => SubmissionComment::MAX_BODY_LENGTH,
        ]);
    }

    public function storeComment(
        StoreSubmissionCommentRequest $request,
        Submission $submission,
        ContentFilterService $contentFilter,
        ContentRiskService $contentRisk,
        IpHasher $ipHasher,
    ): JsonResponse {
        abort_unless($submission->status === 'approved', 404);

        $body = $request->string('body')->toString();

        if ($contentFilter->containsBlockedContent($body)) {
            throw ValidationException::withMessages([
                'body' => 'Your comment contains content that is not allowed.',
            ]);
        }

        [$parentId, $depth] = $this->placeComment($submission, $request->input('parent_id'));

        $risk = $contentRisk->assess($body);
        $held = $risk->has('contact_details') || $risk->level() === 'high';
        $ipHash = $ipHasher->hash($request->ip());

        $comment = new SubmissionComment([
            'submission_id' => $submission->id,
            'parent_id' => $parentId,
            'depth' => $depth,
            'body' => $body,
            'status' => $held ? 'held' : 'visible',
            'author_token' => WallVisitor::token($request),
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

        return response()->json([
            'item' => [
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
            ],
            'held' => $held,
            'commentCount' => $submission->comments()->visible()->count(),
            // The same resources the wall shows after a post that reads as
            // someone in trouble. A comment is no less a cry for help.
            'support' => $risk->has('self_harm') ? [
                'message' => 'Before you go — if any of that was heavier than it looked, these people are awake and will talk to you.',
                'lines' => config('moderation.support.lines', []),
            ] : null,
        ]);
    }

    /**
     * One vote per browser per comment. Pressing the arrow already lit takes
     * the vote back; pressing the other one flips it.
     */
    public function voteComment(Request $request, SubmissionComment $comment): JsonResponse
    {
        $this->ensureLive($comment);

        $validated = $request->validate([
            'value' => ['required', 'integer', 'in:1,-1'],
        ]);

        $value = (int) $validated['value'];
        $token = WallVisitor::token($request);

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

        return response()->json([
            'score' => (int) $comment->votes()->sum('value'),
            'your_vote' => $yours,
        ]);
    }

    public function reportComment(Request $request, SubmissionComment $comment, IpHasher $ipHasher): JsonResponse
    {
        $this->ensureLive($comment);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'in:'.implode(',', SubmissionCommentReport::REASONS)],
        ]);

        $token = WallVisitor::token($request);

        // One open report per visitor per comment: a second press is the same
        // person, and a queue full of duplicates hides the real ones.
        $report = SubmissionCommentReport::query()
            ->open()
            ->where('submission_comment_id', $comment->id)
            ->where('reporter_token', $token)
            ->first()
            ?? SubmissionCommentReport::create([
                'submission_comment_id' => $comment->id,
                'reason' => $validated['reason'],
                'reporter_token' => $token,
                'ip_hash' => $ipHasher->hash($request->ip()),
            ]);

        return response()->json(['reported' => true, 'id' => $report->id]);
    }

    /** A comment can be voted on or reported only while anyone can see it. */
    private function ensureLive(SubmissionComment $comment): void
    {
        abort_unless(
            $comment->isVisible() && $comment->submission()->where('status', 'approved')->exists(),
            404,
        );
    }

    /**
     * The whole conversation, nested. A post's comments load in one query and
     * are assembled in memory — the indent cap keeps the recursion shallow.
     *
     * Taken-down comments are loaded with the rest rather than filtered out in
     * SQL: dropping one would orphan every reply beneath it. A hidden comment
     * with replies under it stays as a "[removed]" marker, its text left out.
     * A held one is shown only to the browser that wrote it.
     *
     * @return list<array<string, mixed>>
     */
    private function commentTree(Submission $submission, string $token): array
    {
        $rows = $submission->comments()
            ->withSum('votes as score', 'value')
            ->orderBy('id')
            ->get();

        if ($rows->isEmpty()) {
            return [];
        }

        $myVotes = SubmissionCommentVote::query()
            ->where('voter_token', $token)
            ->whereIn('submission_comment_id', $rows->pluck('id'))
            ->pluck('value', 'submission_comment_id');

        // Grouped on 0 rather than null: Collection::groupBy turns a null key
        // into '', which is a sharp edge worth stepping around.
        $byParent = $rows->groupBy(fn (SubmissionComment $comment) => $comment->parent_id ?? 0);

        $build = function (int $parentId) use (&$build, $byParent, $myVotes, $token): array {
            $nodes = [];

            foreach ($byParent->get($parentId, new Collection) as $comment) {
                $children = $build($comment->id);
                $yours = $comment->author_token === $token;
                $held = $comment->status === 'held' && $yours;
                $removed = ! $comment->isVisible() && ! $held;

                // A marker earns its place only while something still hangs
                // off it; a removed comment with nothing underneath goes.
                if ($removed && $children === []) {
                    continue;
                }

                $nodes[] = [
                    'id' => $comment->id,
                    'parent_id' => $comment->parent_id,
                    'depth' => $comment->depth,
                    'removed' => $removed,
                    'held' => $held,
                    'body' => $removed ? null : $comment->body,
                    'created_at' => $comment->created_at,
                    'score' => $removed ? 0 : (int) ($comment->score ?? 0),
                    'your_vote' => $removed ? 0 : (int) ($myVotes[$comment->id] ?? 0),
                    'is_yours' => ! $removed && $yours,
                    'children' => $children,
                ];
            }

            return $nodes;
        };

        return $build(0);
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

    /**
     * The rail's "More from the wall": the newest few approved posts other
     * than this one, so a reader who finishes here has somewhere to go.
     *
     * @return list<array<string, mixed>>
     */
    private function morePosts(Submission $submission): array
    {
        return Submission::query()
            ->approved()
            ->whereKeyNot($submission->id)
            ->orderByDesc('reviewed_at')
            ->limit(self::MORE_POSTS_LIMIT)
            ->select(['id', 'content', 'reviewed_at'])
            ->withSum('votes as score', 'value')
            ->withCount(['comments as comment_count' => fn ($comments) => $comments->visible()])
            ->get()
            ->map(fn (Submission $post) => [
                'id' => $post->id,
                'content' => $post->content,
                'reviewed_at' => $post->reviewed_at,
                'score' => (int) ($post->score ?? 0),
                'comment_count' => (int) $post->comment_count,
            ])
            ->all();
    }
}
