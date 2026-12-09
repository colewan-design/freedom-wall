<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Submission;
use App\Models\SubmissionReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Reports against posts that are already on the wall. Every post was read
 * before it went up, so this is the second look: take it down, or decide it
 * stands. Either call closes every open report against the post.
 *
 * Taking a post down marks it rejected, which removes it from the wall and the
 * app. It does not reach anything already shared to Facebook.
 */
class WallPostModerationController extends Controller
{
    /** A reader's reason, in the vocabulary the rejection column already uses. */
    private const REASON_TO_REJECTION = [
        'harassment' => 'bullying',
        'personal-info' => 'privacy',
        'hate' => 'hate',
        'spam' => 'spam',
        'other' => 'other',
    ];

    public function reports(Request $request): JsonResponse
    {
        $limit = min(50, max(1, (int) $request->query('limit', 10)));

        $reports = SubmissionReport::query()
            ->open()
            ->with('submission:id,content,status')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();

        return response()->json([
            'items' => $reports->map(fn (SubmissionReport $report) => [
                'id' => $report->id,
                'reason' => $report->reason,
                'created_at' => $report->created_at,
                'post' => $report->submission?->only(['id', 'content', 'status']),
                'report_count' => SubmissionReport::query()->open()->where('submission_id', $report->submission_id)->count(),
            ])->all(),
            'openCount' => SubmissionReport::query()->open()->count(),
        ]);
    }

    public function takeDown(Submission $submission): JsonResponse
    {
        if ($submission->status === 'approved') {
            $reason = SubmissionReport::query()
                ->open()
                ->where('submission_id', $submission->id)
                ->latest('id')
                ->value('reason');

            $submission->status = 'rejected';
            $submission->rejection_reason = self::REASON_TO_REJECTION[$reason] ?? 'other';
            $submission->save();
        }

        $this->resolve($submission);

        return response()->json(['status' => $submission->status]);
    }

    public function keep(Submission $submission): JsonResponse
    {
        $this->resolve($submission);

        return response()->json(['status' => $submission->status]);
    }

    private function resolve(Submission $submission): void
    {
        SubmissionReport::query()
            ->open()
            ->where('submission_id', $submission->id)
            ->update(['status' => 'resolved']);
    }
}
