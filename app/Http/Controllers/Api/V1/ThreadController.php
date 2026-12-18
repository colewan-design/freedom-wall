<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Requests\StoreThreadReplyRequest;
use App\Http\Requests\StoreThreadRequest;
use App\Models\AuthorMute;
use App\Models\Thread;
use App\Models\ThreadReply;
use App\Models\ThreadReport;
use App\Services\Forum\Forum;
use App\Services\ForumVisitor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The community forum, for the app. The rules are Forum's, shared with the website. */
class ThreadController extends ApiController
{
    public function __construct(private readonly Forum $forum) {}

    public function index(Request $request): JsonResponse
    {
        $topic = strtolower(ltrim(trim((string) $request->query('topic', '')), '#'));

        return $this->data([
            'items' => $this->forum->threadList($topic !== '' ? $topic : null),
            'topics' => Thread::TOPICS,
            'stats' => $this->forum->stats(),
        ]);
    }

    public function show(Request $request, Thread $thread): JsonResponse
    {
        abort_unless($thread->isVisible(), 404);

        $this->forum->recordView($request, $thread);

        return $this->data($this->detail($request, $thread));
    }

    public function store(StoreThreadRequest $request): JsonResponse
    {
        $thread = $this->forum->start(
            $request->string('title')->toString(),
            $request->string('body')->toString(),
            $request->string('topic')->toString(),
            ForumVisitor::token($request),
            $request->ip(),
        );

        return $this->data($this->detail($request, $thread->refresh()), 201);
    }

    public function reply(StoreThreadReplyRequest $request, Thread $thread): JsonResponse
    {
        abort_unless($thread->isVisible(), 404);

        $reply = $this->forum->reply(
            $thread,
            $request->string('body')->toString(),
            $request->input('parent_id'),
            ForumVisitor::token($request),
            $request->ip(),
        );

        return $this->data([
            'item' => Forum::newReplyNode($reply),
            'reply_count' => $thread->replies()->visible()->count(),
        ], 201);
    }

    public function vote(Request $request, ThreadReply $reply): JsonResponse
    {
        abort_unless($reply->isVisible() && $reply->thread?->isVisible(), 404);

        $validated = $request->validate([
            'value' => ['required', 'integer', 'in:1,-1'],
        ]);

        return $this->data(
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
        abort_unless($reply->isVisible() && $reply->thread?->isVisible(), 404);

        return $this->fileReport($request, $reply->thread_id, $reply->id);
    }

    /**
     * This phone stops seeing the reply's author, here and in wall comments
     * and chat: a mute is per author token, not per place. Nobody is told.
     */
    public function muteReplyAuthor(Request $request, ThreadReply $reply): JsonResponse
    {
        abort_unless($reply->isVisible() && $reply->thread?->isVisible(), 404);

        return $this->data(['muted' => AuthorMute::mute(ForumVisitor::token($request), $reply->author_token)]);
    }

    private function fileReport(Request $request, int $threadId, ?int $replyId): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'in:'.implode(',', ThreadReport::REASONS)],
        ]);

        $this->forum->report($threadId, $replyId, $validated['reason'], ForumVisitor::token($request), $request->ip());

        return $this->data(['reported' => true]);
    }

    /** @return array<string, mixed> */
    private function detail(Request $request, Thread $thread): array
    {
        $token = ForumVisitor::token($request);

        return $this->forum->detail($thread, $token, AuthorMute::tokensMutedBy($token));
    }
}
