<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreThreadReplyRequest;
use App\Http\Requests\StoreThreadRequest;
use App\Models\Thread;
use App\Models\ThreadReply;
use App\Models\ThreadReport;
use App\Services\Forum\Forum;
use App\Services\ForumVisitor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The community forum: anonymous threads with nested replies.
 *
 * Nobody signs in here; ForumVisitor says who a visitor is, and Forum holds
 * the rules the website and the app share. Anything moderation needs to act on
 * across sessions rides on the hashed IP instead.
 */
class ThreadController extends Controller
{
    private const TRENDING_LIMIT = 5;

    public function __construct(private readonly Forum $forum) {}

    public function index(Request $request): Response
    {
        $open = Thread::query()->visible()->recentlyActive()->first();

        return $this->page($request, $open);
    }

    public function show(Request $request, Thread $thread): Response
    {
        abort_unless($thread->isVisible(), 404);

        return $this->page($request, $thread);
    }

    public function store(StoreThreadRequest $request): RedirectResponse
    {
        $thread = $this->forum->start(
            $request->string('title'),
            $request->string('body'),
            $request->string('topic')->toString(),
            ForumVisitor::token($request),
            $request->ip(),
        );

        return redirect()->route('threads.show', $thread);
    }

    public function storeReply(StoreThreadReplyRequest $request, Thread $thread): JsonResponse
    {
        abort_unless($thread->isVisible(), 404);

        $reply = $this->forum->reply(
            $thread,
            $request->string('body'),
            $request->input('parent_id'),
            ForumVisitor::token($request),
            $request->ip(),
        );

        return response()->json([
            'item' => Forum::newReplyNode($reply),
            'replyCount' => $thread->replies()->visible()->count(),
        ]);
    }

    public function vote(Request $request, ThreadReply $reply): JsonResponse
    {
        abort_unless($reply->isVisible(), 404);

        $validated = $request->validate([
            'value' => ['required', 'integer', 'in:1,-1'],
        ]);

        return response()->json(
            $this->forum->vote($reply, (int) $validated['value'], ForumVisitor::token($request)),
        );
    }

    public function reportThread(Request $request, Thread $thread): JsonResponse
    {
        abort_unless($thread->isVisible(), 404);

        return $this->fileReport($request, $thread->id, null);
    }

    public function reportReply(Request $request, ThreadReply $reply): JsonResponse
    {
        abort_unless($reply->isVisible(), 404);

        return $this->fileReport($request, $reply->thread_id, $reply->id);
    }

    private function fileReport(Request $request, int $threadId, ?int $replyId): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'in:'.implode(',', ThreadReport::REASONS)],
        ]);

        $report = $this->forum->report($threadId, $replyId, $validated['reason'], ForumVisitor::token($request), $request->ip());

        return response()->json(['reported' => true, 'id' => $report->id]);
    }

    private function page(Request $request, ?Thread $thread): Response
    {
        if ($thread) {
            $this->forum->recordView($request, $thread);
        }

        $stats = $this->forum->stats();

        return Inertia::render('Threads/Index', [
            'thread' => $thread ? $this->forum->detail($thread, ForumVisitor::token($request)) : null,
            'threads' => $this->forum->threadList(),
            'trending' => $this->trending(),
            'topics' => Thread::TOPICS,
            'activeTags' => $this->activeTags(),
            'reportReasons' => ThreadReport::REASONS,
            'threadStats' => [
                'totalThreads' => $stats['total_threads'],
                'totalReplies' => $stats['total_replies'],
            ],
        ]);
    }

    /** @return list<array<string, mixed>> */
    private function trending(): array
    {
        return Thread::query()
            ->visible()
            ->withCount(['replies as reply_count' => fn ($query) => $query->visible()])
            ->orderByDesc('views_count')
            ->orderByDesc('id')
            ->limit(self::TRENDING_LIMIT)
            ->get(['id', 'title', 'views_count'])
            ->map(fn (Thread $thread) => [
                'id' => $thread->id,
                'title' => $thread->title,
                'views_count' => $thread->views_count,
                'reply_count' => $thread->reply_count,
            ])
            ->all();
    }

    /**
     * Topics that actually have threads behind them, busiest first — the
     * curated list is what the composer offers, this is what people chose.
     *
     * @return list<string>
     */
    private function activeTags(): array
    {
        return Thread::query()
            ->visible()
            ->groupBy('topic')
            ->orderByRaw('COUNT(*) DESC')
            ->limit(12)
            ->pluck('topic')
            ->all();
    }
}
