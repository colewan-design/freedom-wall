<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\SubmissionComment;
use App\Models\SubmissionCommentReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Takedown for comments on wall posts.
 *
 * Comments go live without review, so this queue holds two kinds of work:
 * what readers reported, and what the risk check held back before anyone saw
 * it. Either way a moderator makes one call per comment — hide it, or let it
 * stand — and that call closes every open report against it. Nothing is
 * deleted; hiding flips a status.
 */
class WallCommentModerationController extends Controller
{
    public function reports(Request $request): JsonResponse
    {
        $limit = min(50, max(1, (int) $request->query('limit', 10)));

        $reports = SubmissionCommentReport::query()
            ->open()
            ->with('comment:id,submission_id,body,status')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();

        return response()->json([
            'items' => $reports->map(fn (SubmissionCommentReport $report) => [
                'id' => $report->id,
                'reason' => $report->reason,
                'created_at' => $report->created_at,
                'comment' => $report->comment?->only(['id', 'submission_id', 'body', 'status']),
            ])->all(),
            'openCount' => SubmissionCommentReport::query()->open()->count(),
        ]);
    }

    public function hide(SubmissionComment $comment): JsonResponse
    {
        return $this->decide($comment, 'hidden');
    }

    /**
     * "Looks fine": the comment stands. For a reported comment that changes
     * nothing on the page; for a held one it is what lets it go live.
     */
    public function restore(SubmissionComment $comment): JsonResponse
    {
        return $this->decide($comment, 'visible');
    }

    private function decide(SubmissionComment $comment, string $status): JsonResponse
    {
        $comment->forceFill(['status' => $status])->save();

        SubmissionCommentReport::query()
            ->open()
            ->where('submission_comment_id', $comment->id)
            ->update(['status' => 'resolved']);

        return response()->json(['status' => $status]);
    }
}
