<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Requests\StoreChatMessageRequest;
use App\Http\Requests\UpdateChatNicknameRequest;
use App\Models\ChatMessage;
use App\Services\Chat\ChatNickname;
use App\Services\Chat\ChatRoom;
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
        $after = $request->query('after');
        $items = filled($after) ? $this->room->after((int) $after) : $this->room->latest();

        $presence = $this->room->presence();
        $stats = $this->room->stats();

        return $this->data([
            'items' => $items->map(fn (ChatMessage $message) => self::message($message))->values()->all(),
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
        $message = $this->room->send(
            ChatNickname::for($request),
            $request->string('content')->toString(),
            $request->ip(),
        );

        return $this->data([
            'item' => self::message($message),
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

    /** @return array{id: int, nickname: string, content: string, sent_at: mixed} */
    private static function message(ChatMessage $message): array
    {
        return [
            'id' => $message->id,
            'nickname' => $message->nickname,
            'content' => $message->content,
            'sent_at' => $message->sent_at,
        ];
    }
}
