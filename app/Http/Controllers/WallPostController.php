<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreSubmissionCommentRequest;
use App\Models\Submission;
use App\Models\SubmissionComment;
use App\Models\SubmissionCommentReport;
use App\Models\SubmissionVote;
use App\Services\Wall\WallFeed;
use App\Services\Wall\WallWriter;
use App\Services\WallVisitor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * One wall post on its own page, with the conversation under it.
 *
 * The post went through the approval queue; its comments do not. They go live
 * as they are written, the same as replies in the forum, and readers report
 * what should come down. The rules live in WallWriter and WallFeed, which the
 * app's API shares.
 */
class WallPostController extends Controller
{
    public function __construct(
        private readonly WallFeed $feed,
        private readonly WallWriter $writer,
    ) {}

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
            'comments' => $this->feed->commentTree($submission, $token),
            'morePosts' => $this->morePosts($submission),
            'reportReasons' => SubmissionCommentReport::REASONS,
            'maxCommentLength' => SubmissionComment::MAX_BODY_LENGTH,
        ]);
    }

    public function storeComment(StoreSubmissionCommentRequest $request, Submission $submission): JsonResponse
    {
        abort_unless($submission->status === 'approved', 404);

        $result = $this->writer->comment(
            $submission,
            $request->string('body')->toString(),
            $request->input('parent_id'),
            WallVisitor::token($request),
            $request->ip(),
        );

        return response()->json([
            'item' => WallWriter::newCommentNode($result['comment'], $result['held']),
            'held' => $result['held'],
            'commentCount' => $submission->comments()->visible()->count(),
            'support' => WallWriter::commentSupport($result['risk']),
        ]);
    }

    /**
     * One vote per browser per comment. Pressing the arrow already lit takes
     * the vote back; pressing the other one flips it.
     */
    public function voteComment(Request $request, SubmissionComment $comment): JsonResponse
    {
        abort_unless(WallWriter::isLive($comment), 404);

        $validated = $request->validate([
            'value' => ['required', 'integer', 'in:1,-1'],
        ]);

        return response()->json(
            $this->writer->voteComment($comment, (int) $validated['value'], WallVisitor::token($request)),
        );
    }

    public function reportComment(Request $request, SubmissionComment $comment): JsonResponse
    {
        abort_unless(WallWriter::isLive($comment), 404);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'in:'.implode(',', SubmissionCommentReport::REASONS)],
        ]);

        $report = $this->writer->reportComment($comment, $validated['reason'], WallVisitor::token($request), $request->ip());

        return response()->json(['reported' => true, 'id' => $report->id]);
    }

    /** @return list<array<string, mixed>> */
    private function morePosts(Submission $submission): array
    {
        return $this->feed->morePosts($submission)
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
