<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Requests\StoreSubmissionRequest;
use App\Models\Submission;
use App\Models\SubmissionReport;
use App\Services\Wall\WallWriter;
use App\Services\WallVisitor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Posting to the wall from the app, and voting on or reporting a post.
 *
 * A post goes into the same pending queue as one from the website. The app
 * gets a random receipt back and can ask later what became of the post; the
 * server keeps only the receipt's hash, so a submission still holds nothing
 * that leads back to a phone.
 */
class SubmissionController extends ApiController
{
    private const MAX_RECEIPTS_PER_CHECK = 50;

    public function __construct(private readonly WallWriter $writer) {}

    public function store(StoreSubmissionRequest $request): JsonResponse
    {
        $receipt = Str::random(40);

        [, $risk] = $this->writer->submit(
            $request->string('content')->toString(),
            $request->string('category')->toString(),
            $request->file('images', []),
            $request->ip(),
            hash('sha256', $receipt),
        );

        return $this->data([
            'receipt' => $receipt,
            'status' => 'pending',
            'support' => $risk->has('self_harm') ? config('moderation.support') : null,
        ], 201);
    }

    /** What became of each post this phone sent: pending, approved or rejected. */
    public function receipts(Request $request): JsonResponse
    {
        $receipts = collect((array) $request->query('r', []))
            ->filter(fn ($receipt) => is_string($receipt) && $receipt !== '' && strlen($receipt) <= 100)
            ->unique()
            ->take(self::MAX_RECEIPTS_PER_CHECK)
            ->values();

        if ($receipts->isEmpty()) {
            return $this->data([]);
        }

        $byHash = $receipts->mapWithKeys(fn (string $receipt) => [hash('sha256', $receipt) => $receipt]);

        $statuses = Submission::query()
            ->whereIn('receipt_hash', $byHash->keys())
            ->get(['id', 'status', 'receipt_hash'])
            ->map(fn (Submission $submission) => [
                'receipt' => $byHash[$submission->receipt_hash],
                'status' => $submission->status,
                'post_id' => $submission->status === 'approved' ? $submission->id : null,
            ])
            ->values()
            ->all();

        return $this->data($statuses);
    }

    public function vote(Request $request, Submission $submission): JsonResponse
    {
        abort_unless($submission->status === 'approved', 404);

        $validated = $request->validate([
            'value' => ['required', 'integer', 'in:1,-1'],
        ]);

        return $this->data(
            $this->writer->votePost($submission, (int) $validated['value'], WallVisitor::token($request)),
        );
    }

    public function report(Request $request, Submission $submission): JsonResponse
    {
        abort_unless($submission->status === 'approved', 404);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'in:'.implode(',', SubmissionReport::REASONS)],
        ]);

        $this->writer->reportPost($submission, $validated['reason'], WallVisitor::token($request), $request->ip());

        return $this->data(['reported' => true]);
    }
}
