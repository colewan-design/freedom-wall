<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\JobListing;
use App\Services\Jobs\JobBoard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * JobRadar's board, for the app: the same filters and the same listings the
 * website shows. The app opens `apply_url` in the browser and never collects
 * an application itself.
 */
class JobController extends ApiController
{
    /** The app shows one long list; this is plenty for a filtered board. */
    private const LIMIT = 50;

    public function __construct(private readonly JobBoard $board) {}

    public function index(Request $request): JsonResponse
    {
        $filtered = $this->board->filtered(JobListing::query()->approved(), $this->board->filters($request));

        $total = (clone $filtered)->count();
        $listings = $filtered
            ->latestDiscovered()
            ->withCount('sources')
            ->limit(self::LIMIT)
            ->get();

        return $this->data([
            'items' => $listings->map(fn (JobListing $listing) => JobBoard::card($listing))->all(),
            'total' => $total,
            ...$this->board->options(),
            'insights' => $this->board->counts(),
        ]);
    }

    public function show(JobListing $listing): JsonResponse
    {
        // Closed listings stay readable — someone may have saved one — but
        // pending and rejected ones were never public.
        abort_unless(in_array($listing->status, ['approved', 'closed'], true), 404);

        $listing->load('sources')->loadCount('sources');

        return $this->data([
            'listing' => JobBoard::card($listing),
            'description' => $listing->description,
            'published_at' => $listing->published_at,
            'missing' => $listing->missingFields(),
            'status' => $listing->status,
            'sources' => $listing->sources->map(fn ($source) => [
                'id' => $source->id,
                'label' => $source->label,
                'url' => $source->url,
                'first_seen_at' => $source->first_seen_at,
            ])->all(),
            'similar' => $this->board->similar($listing),
        ]);
    }
}
