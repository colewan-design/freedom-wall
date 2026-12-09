<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreSubmissionRequest;
use App\Models\Submission;
use App\Models\SubmissionVote;
use App\Services\TurnstileService;
use App\Services\Wall\WallWriter;
use App\Services\WallVisitor;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class SubmissionController extends Controller
{
    private const WALL_POST_LIMIT = 50;

    public function store(
        StoreSubmissionRequest $request,
        WallWriter $writer,
        TurnstileService $turnstile,
    ): RedirectResponse {
        $content = $request->string('content')->toString();

        $writer->assertPostAllowed($content);

        if (! $turnstile->verify($request->input('captchaToken'), $request->ip())) {
            throw ValidationException::withMessages([
                'captchaToken' => 'CAPTCHA verification failed. Please try again.',
            ]);
        }

        // Advisory only — the submission is stored and queued either way. All
        // the risk score decides is where in the queue an admin meets it.
        [, $risk] = $writer->submit(
            $content,
            $request->string('category')->toString(),
            $request->file('images', []),
            $request->ip(),
        );

        if ($risk->has('self_harm')) {
            return redirect()->route('wall')
                ->with('success', 'Submitted! Our team will review it before posting.')
                ->with('support', config('moderation.support'));
        }

        return redirect()->route('wall')->with('success', 'Submitted! Our team will review it before posting.');
    }

    public function wall(Request $request): Response
    {
        // select() before withSum(): passing columns to get() instead would be
        // ignored once the aggregate has put a select on the query, and the
        // rows would come back holding nothing but the score.
        $posts = Submission::query()
            ->approved()
            ->orderByDesc('reviewed_at')
            ->limit(self::WALL_POST_LIMIT)
            ->select(['id', 'content', 'image_url', 'images', 'reviewed_at'])
            ->withSum('votes as score', 'value')
            ->withCount([
                'votes as upvotes' => fn ($votes) => $votes->where('value', 1),
                'votes as downvotes' => fn ($votes) => $votes->where('value', -1),
                'comments as comment_count' => fn ($comments) => $comments->visible(),
            ])
            ->get();

        $scored = $this->scoredPosts();

        // One lookup for the feed and the leaderboard together: a post can sit
        // in both, and asking twice would only disagree with itself.
        $yourVotes = SubmissionVote::query()
            ->whereIn('submission_id', $posts->pluck('id')->merge($scored->pluck('id'))->unique())
            ->where('voter_token', $this->voterToken($request))
            ->pluck('value', 'submission_id');

        $posts->each(function (Submission $post) use ($yourVotes) {
            // withSum leaves null on a post nobody has voted on.
            $post->score = (int) ($post->score ?? 0);
            $post->your_vote = (int) ($yourVotes[$post->id] ?? 0);
        });

        return Inertia::render('Wall', [
            'posts' => $posts,
            'categories' => Submission::CATEGORIES,
            'stats' => $this->wallStats(),
            'postBoard' => $this->postBoard($scored, $yourVotes),
            'voteTotal' => SubmissionVote::query()->count(),
            // The hashtag directory in the sidebar.
            'tagCounts' => $this->tagCounts(),
        ]);
    }

    /**
     * Every post anyone has voted on, best score first.
     *
     * Pulled in one go and bucketed into the leaderboard's time windows in
     * PHP: four windowed queries would each drag the same vote subquery
     * across the whole wall. whereHas keeps it to posts with votes, which the
     * unique index on submission_votes answers from the index alone.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, Submission>
     */
    private function scoredPosts(): \Illuminate\Database\Eloquent\Collection
    {
        return Submission::query()
            ->approved()
            ->whereHas('votes')
            ->select(['id', 'content', 'reviewed_at'])
            ->withSum('votes as score', 'value')
            ->withCount([
                'votes',
                'votes as upvotes' => fn ($votes) => $votes->where('value', 1),
                'votes as downvotes' => fn ($votes) => $votes->where('value', -1),
            ])
            ->orderByDesc('score')
            // Between equal scores, the post more people weighed in on wins:
            // ten votes that cancel out still beat one stray vote.
            ->orderByDesc('votes_count')
            ->orderByDesc('reviewed_at')
            // A guard, not a product rule: the board shows six, and no window
            // needs more candidates than this to fill them.
            ->limit(500)
            ->get();
    }

    /**
     * The leaderboard: the best-scoring posts, by when they were posted.
     *
     * Any voted-on post that has not gone negative makes it. Up and down
     * votes cancel often enough that a strictly-positive board sat nearly
     * empty while dozens of votes had been cast; a post on zero people argued
     * over still earns a row. Negatives stay off — the board would otherwise
     * be pointing at the posts people liked least.
     *
     * @param  \Illuminate\Database\Eloquent\Collection<int, Submission>  $scored
     * @param  \Illuminate\Support\Collection<int, int>  $yourVotes
     * @return array<string, list<array<string, mixed>>>
     */
    private function postBoard($scored, $yourVotes): array
    {
        $windows = [
            // The app runs on UTC, but "today" for the wall's readers starts at
            // Manila midnight — UTC midnight is 8am there, so a post from the
            // early hours would otherwise count as yesterday's.
            'today' => now('Asia/Manila')->startOfDay(),
            'week' => now()->subDays(7),
            'month' => now()->subDays(30),
            'all' => null,
        ];

        $board = [];

        foreach ($windows as $window => $since) {
            $board[$window] = $scored
                ->filter(function (Submission $post) use ($since) {
                    if ((int) ($post->score ?? 0) < 0) {
                        return false;
                    }

                    return $since === null
                        || ($post->reviewed_at !== null && $post->reviewed_at->gte($since));
                })
                ->take(6)
                ->map(fn (Submission $post) => [
                    'id' => $post->id,
                    'content' => $post->content,
                    'reviewed_at' => $post->reviewed_at,
                    'score' => (int) $post->score,
                    // The net score alone reads "0" on a post five people
                    // liked and five didn't, which looks like nobody voted.
                    'upvotes' => (int) $post->upvotes,
                    'downvotes' => (int) $post->downvotes,
                    'your_vote' => (int) ($yourVotes[$post->id] ?? 0),
                ])
                ->values()
                ->all();
        }

        return $board;
    }

    /**
     * One vote per browser per post, up or down.
     *
     * Pressing the arrow already lit takes the vote back, and pressing the
     * other one flips it — either way the browser still owns a single row, so
     * no amount of clicking moves a post's score by more than one.
     */
    public function vote(Request $request, Submission $submission, WallWriter $writer): JsonResponse
    {
        abort_unless($submission->status === 'approved', 404);

        $validated = $request->validate([
            'value' => ['required', 'integer', 'in:1,-1'],
        ]);

        $result = $writer->votePost($submission, (int) $validated['value'], $this->voterToken($request));

        return response()->json([
            'score' => $result['score'],
            'your_vote' => $result['your_vote'],
        ]);
    }

    /**
     * The browser's vote identity. Paired with the unique index on
     * (submission_id, voter_token), a browser holds at most one vote per post
     * however many times the arrows are pressed.
     */
    private function voterToken(Request $request): string
    {
        return WallVisitor::token($request);
    }

    /**
     * Counted straight from the database rather than from $posts, which only
     * holds the most recent WALL_POST_LIMIT rows — the totals describe the whole
     * wall, not the slice currently rendered.
     */
    private function wallStats(): array
    {
        $total = Submission::query()->approved()->count();

        $withPhotos = Submission::query()
            ->approved()
            ->where(function (Builder $query) {
                $query
                    ->whereJsonLength('images', '>', 0)
                    ->orWhere(function (Builder $legacy) {
                        // Rows predating the images column still carry a single image_url.
                        $legacy->whereNotNull('image_url')->where('image_url', '!=', '');
                    });
            })
            ->count();

        $today = Submission::query()
            ->approved()
            ->where('reviewed_at', '>=', now()->startOfDay())
            ->count();

        return [
            'total' => $total,
            'withPhotos' => $withPhotos,
            'textOnly' => $total - $withPhotos,
            'today' => $today,
        ];
    }

    /**
     * How many approved posts carry each hashtag, for the sidebar directory.
     *
     * The tag lives in the post body rather than in a column (see
     * withCategoryHashtag), so this counts in PHP over two columns instead of
     * reaching for MySQL string functions the SQLite test database lacks.
     *
     * @return list<array{tag: string, count: int}>
     */
    private function tagCounts(): array
    {
        $tally = [];

        Submission::query()
            ->approved()
            ->select(['id', 'content'])
            ->chunkById(500, function ($submissions) use (&$tally) {
                foreach ($submissions as $submission) {
                    $tag = $this->tagOf($submission->content);

                    if ($tag !== null) {
                        $tally[$tag] = ($tally[$tag] ?? 0) + 1;
                    }
                }
            });

        // Count first, then alphabetically, so a tie renders the same order on
        // every request instead of shuffling with whatever the database returns.
        uksort($tally, fn (string $a, string $b) => [$tally[$b], $a] <=> [$tally[$a], $b]);

        $ranked = [];
        foreach (array_slice($tally, 0, 12, true) as $tag => $count) {
            $ranked[] = ['tag' => $tag, 'count' => $count];
        }

        return $ranked;
    }

    /**
     * The trailing hashtag a post was filed under, lowercased. Hashtags that
     * appear mid-sentence are the author's own and are left out of the counts.
     */
    private function tagOf(?string $content): ?string
    {
        if ($content === null) {
            return null;
        }

        return preg_match('/#([\p{L}\p{N}_-]{1,32})\s*$/u', $content, $matches) === 1
            ? mb_strtolower($matches[1])
            : null;
    }

}
