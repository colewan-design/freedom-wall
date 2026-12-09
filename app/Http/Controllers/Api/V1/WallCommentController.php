<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Requests\StoreSubmissionCommentRequest;
use App\Models\Submission;
use App\Models\SubmissionComment;
use App\Models\SubmissionCommentReport;
use App\Services\Wall\WallWriter;
use App\Services\WallVisitor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Comments under wall posts, for the app: write, vote, report, and mute an author. */
class WallCommentController extends ApiController
{
    public function __construct(private readonly WallWriter $writer) {}

    public function store(StoreSubmissionCommentRequest $request, Submission $submission): JsonResponse
    {
        abort_unless($submission->status === 'approved', 404);

        $result = $this->writer->comment(
            $submission,
            $request->string('body')->toString(),
            $request->input('parent_id'),
            WallVisitor::token($request),
            $request->ip(),
        );

        return $this->data([
            'item' => WallWriter::newCommentNode($result['comment'], $result['held']),
            'held' => $result['held'],
            'comment_count' => $submission->comments()->visible()->count(),
            'support' => WallWriter::commentSupport($result['risk']),
        ], 201);
    }

    public function vote(Request $request, SubmissionComment $comment): JsonResponse
    {
        abort_unless(WallWriter::isLive($comment), 404);

        $validated = $request->validate([
            'value' => ['required', 'integer', 'in:1,-1'],
        ]);

        return $this->data(
            $this->writer->voteComment($comment, (int) $validated['value'], WallVisitor::token($request)),
        );
    }

    public function report(Request $request, SubmissionComment $comment): JsonResponse
    {
        abort_unless(WallWriter::isLive($comment), 404);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'in:'.implode(',', SubmissionCommentReport::REASONS)],
        ]);

        $this->writer->reportComment($comment, $validated['reason'], WallVisitor::token($request), $request->ip());

        return $this->data(['reported' => true]);
    }

    /** This phone stops seeing the comment's author. Nobody is told. */
    public function muteAuthor(Request $request, SubmissionComment $comment): JsonResponse
    {
        abort_unless(WallWriter::isLive($comment), 404);

        $muted = $this->writer->muteAuthorOf($comment, WallVisitor::token($request));

        return $this->data(['muted' => $muted]);
    }
}
