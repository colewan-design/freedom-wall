<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Requests\StoreChatMessageRequest;
use App\Http\Requests\UpdateChatNicknameRequest;
use App\Models\AuthorMute;
use App\Models\ChatMessage;
use App\Models\ChatMessageReport;
use App\Services\Chat\ChatNickname;
use App\Services\Chat\ChatRoom;
use App\Services\ForumVisitor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The global chat room, for the app. Same room, same filter as the website. */
class ChatController extends ApiController
{
    public function __construct(private readonly ChatRoom $room) {}

    /**
     * The room's recent history, or with `after` only what the app has not
     * seen yet. Presence and counts ride along on every poll.
     */
    public function index(Request $request): JsonResponse
    {
        $token = ForumVisitor::token($request);
        $muted = AuthorMute::tokensMutedBy($token);

        $after = $request->query('after');
        $items = filled($after)
            ? $this->room->after((int) $after, ChatRoom::POLL_LIMIT, $muted)
            : $this->room->latest(ChatRoom::HISTORY_LIMIT, $muted);

        $presence = $this->room->presence();
        $stats = $this->room->stats();

        return $this->data([
            'items' => $items->map(fn (ChatMessage $message) => self::message($message, $token))->values()->all(),
            'nickname' => ChatNickname::for($request),
            'presence' => [
                'members' => array_map(fn (array $member) => [
                    'nickname' => $member['nickname'],
                    'last_sent_at' => $member['last_sent_at'],
                ], $presence['members']),
                'online_count' => $presence['online_count'],
                'window_minutes' => $presence['window_minutes'],
            ],
            'stats' => [
                'total_messages' => $stats['total'],
                'messages_today' => $stats['today'],
                'poll_seconds' => ChatRoom::POLL_SECONDS,
            ],
        ]);
    }

    public function store(StoreChatMessageRequest $request): JsonResponse
    {
        $token = ForumVisitor::token($request);
        $message = $this->room->send(
            ChatNickname::for($request),
            $request->string('content')->toString(),
            $request->ip(),
            $token,
        );

        return $this->data([
            'item' => self::message($message, $token),
            'nickname' => $message->nickname,
        ], 201);
    }

    public function nickname(UpdateChatNicknameRequest $request): JsonResponse
    {
        $nickname = trim($request->string('nickname')->toString());

        $this->room->assertNicknameAllowed($nickname);
        ChatNickname::set($request, $nickname);

        return $this->data(['nickname' => $nickname]);
    }

    public function report(Request $request, ChatMessage $message): JsonResponse
    {
        abort_unless($message->isVisible(), 404);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'in:'.implode(',', ChatMessageReport::REASONS)],
        ]);

        $this->room->report($message, $validated['reason'], ForumVisitor::token($request), $request->ip());

        return $this->data(['reported' => true]);
    }

    /** This phone stops seeing the message's author. Nobody is told. */
    public function muteAuthor(Request $request, ChatMessage $message): JsonResponse
    {
        abort_unless($message->isVisible(), 404);

        return $this->data(['muted' => $this->room->muteAuthorOf($message, ForumVisitor::token($request))]);
    }

    /** @return array{id: int, nickname: string, content: string, sent_at: mixed, is_yours: bool} */
    private static function message(ChatMessage $message, string $token): array
    {
        return [
            'id' => $message->id,
            'nickname' => $message->nickname,
            'content' => $message->content,
            'sent_at' => $message->sent_at,
            // Lets the app leave Report and Mute off your own messages.
            'is_yours' => $message->author_token !== null && $message->author_token === $token,
        ];
    }
}
