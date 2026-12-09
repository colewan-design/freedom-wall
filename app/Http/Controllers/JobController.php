<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreJobListingRequest;
use App\Models\JobListing;
use App\Models\JobSave;
use App\Services\ContentFilterService;
use App\Services\IpHasher;
use App\Services\Jobs\JobBoard;
use App\Services\Jobs\JobIngestor;
use App\Services\TurnstileService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * JobRadar's public side: the board, a listing's page, and the "share a job"
 * form. Anyone can read and share; saving and monitors need a student account
 * and live in JobTrackerController.
 */
class JobController extends Controller
{
    private const PER_PAGE = 20;

    private const REPORTED_KEY = 'jobs_reported';

    /** Reports from different sessions before a live listing goes back to the queue. */
    private const REPORTS_TO_PULL = 3;

    public function __construct(private readonly JobBoard $board) {}

    public function index(Request $request): Response
    {
        $filters = $this->board->filters($request);

        $listings = $this->board->filtered(JobListing::query()->approved(), $filters)
            ->latestDiscovered()
            ->withCount('sources')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        $savedIds = $this->student($request)
            ? JobSave::query()->where('user_id', $request->user()->id)->pluck('job_listing_id')->all()
            : [];

        return Inertia::render('Jobs/Index', [
            'listings' => [
                'data' => $listings->getCollection()->map(fn (JobListing $listing) => $this->card($listing))->all(),
                'page' => $listings->currentPage(),
                'lastPage' => $listings->lastPage(),
                'total' => $listings->total(),
                'prevUrl' => $listings->previousPageUrl(),
                'nextUrl' => $listings->nextPageUrl(),
            ],
            'filters' => $filters,
            'savedIds' => $savedIds,
            'canTrack' => $this->student($request) !== null,
            'options' => [...$this->board->options(), 'employers' => $this->board->employers()],
            'insights' => $this->insights(),
        ]);
    }

    public function show(Request $request, JobListing $listing): Response
    {
        // Closed listings stay readable — someone may have saved one — but
        // pending and rejected ones were never public.
        abort_unless(in_array($listing->status, ['approved', 'closed'], true), 404);

        $listing->load('sources');
        $save = $this->student($request)
            ? JobSave::query()->where('user_id', $request->user()->id)->where('job_listing_id', $listing->id)->first()
            : null;

        return Inertia::render('Jobs/Show', [
            'listing' => [
                ...$this->card($listing),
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
            ],
            'save' => $save?->only(['id', 'status', 'notes', 'applied_on', 'follow_up_on']),
            'canTrack' => $this->student($request) !== null,
            'statuses' => JobSave::STATUSES,
            'alreadyReported' => in_array($listing->id, (array) $request->session()->get(self::REPORTED_KEY, []), true),
            'similar' => $this->board->similar($listing),
            'options' => $this->board->options(),
        ]);
    }

    public function store(
        StoreJobListingRequest $request,
        ContentFilterService $contentFilter,
        TurnstileService $turnstile,
        IpHasher $ipHasher,
        JobIngestor $ingestor,
    ): RedirectResponse {
        $data = $request->listingData();

        foreach (['title', 'employer', 'description'] as $field) {
            if (filled($data[$field] ?? null) && $contentFilter->containsBlockedContent($data[$field])) {
                throw ValidationException::withMessages([$field => 'This contains content that is not allowed.']);
            }
        }

        // Signed-in students have already proved they are people.
        if (! $this->student($request) && ! $turnstile->verify($request->input('captchaToken'), $request->ip())) {
            throw ValidationException::withMessages(['captchaToken' => 'Please complete the CAPTCHA challenge.']);
        }

        $listing = $ingestor->submit($data, $request->user()?->id, $ipHasher->hash($request->ip()));

        $message = $listing->isApproved()
            ? 'That job is already on the board — your link was added to it as another source.'
            : 'Thanks! A moderator checks every shared job before it goes up.';

        return redirect()->route('jobs.index')->with('success', $message);
    }

    /**
     * A reader thinks this posting is a scam or gone. Enough separate reports
     * pull it back into the queue until a moderator looks again.
     */
    public function report(Request $request, JobListing $listing): JsonResponse
    {
        abort_unless($listing->isApproved(), 404);

        $request->validate(['reason' => ['required', Rule::in(['scam', 'closed', 'wrong-info', 'spam'])]]);

        $reported = (array) $request->session()->get(self::REPORTED_KEY, []);

        if (! in_array($listing->id, $reported, true)) {
            $flags = (array) $listing->safety_flags;
            $count = (int) ($flags['reported'] ?? 0) + 1;
            $flags['reported'] = $count;

            $listing->forceFill([
                'safety_flags' => $flags,
                'status' => $count >= self::REPORTS_TO_PULL ? 'pending' : $listing->status,
            ])->save();

            $request->session()->put(self::REPORTED_KEY, [...$reported, $listing->id]);
        }

        return response()->json(['reported' => true]);
    }

    /**
     * A listing as a card. Kept here for JobTrackerController and anything
     * else that already calls it; the card itself is JobBoard's.
     *
     * @return array<string, mixed>
     */
    public static function cardFor(JobListing $listing): array
    {
        return JobBoard::card($listing);
    }

    /** @return array<string, mixed> */
    private function card(JobListing $listing): array
    {
        return JobBoard::card($listing);
    }

    /**
     * The board's numbers in the camelCase the Vue page reads.
     *
     * @return array<string, mixed>
     */
    private function insights(): array
    {
        $counts = $this->board->counts();

        return [
            'open' => $counts['open'],
            'thisWeek' => $counts['this_week'],
            'remote' => $counts['remote'],
            'government' => $counts['government'],
            'sources' => $counts['sources'],
            'topLocations' => $this->board->topLocations(),
            'topEmployers' => $this->board->topEmployers(),
        ];
    }

    /** The signed-in, verified student, or null for everyone else. */
    private function student(Request $request): ?\App\Models\User
    {
        $user = $request->user();

        return $user && $user->role === 'student' && $user->hasVerifiedEmail() ? $user : null;
    }
}
