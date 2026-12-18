<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreChatMessageRequest;
use App\Http\Requests\UpdateChatNicknameRequest;
use App\Services\Chat\ChatNickname;
use App\Services\Chat\ChatRoom;
use App\Services\ForumVisitor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The website's chat page and its polling endpoints. The room itself (history,
 * presence, the filter every message passes) lives in ChatRoom, which the
 * app's API shares.
 */
class ChatController extends Controller
{
    public function index(Request $request, ChatRoom $room): Response
    {
        $stats = $room->stats();

        return Inertia::render('Chat', [
            'messages' => $room->latest()->all(),
            'chatNickname' => ChatNickname::for($request),
            'chatStats' => [
                'totalMessages' => $stats['total'],
                'messagesToday' => $stats['today'],
                'pollLabel' => 'Every '.ChatRoom::POLL_SECONDS.' sec',
            ],
            'chatPresence' => $this->presence($room),
        ]);
    }

    public function fetch(Request $request, ChatRoom $room): JsonResponse
    {
        $afterId = max(0, (int) $request->query('after_id', 0));

        return response()->json([
            'items' => $room->after($afterId),
            'nickname' => ChatNickname::for($request),
            'presence' => $this->presence($room),
        ]);
    }

    public function store(StoreChatMessageRequest $request, ChatRoom $room): JsonResponse
    {
        $message = $room->send(
            ChatNickname::for($request),
            $request->string('content'),
            $request->ip(),
            ForumVisitor::token($request),
        );

        return response()->json([
            'item' => $message->only(['id', 'nickname', 'content', 'sent_at']),
            'nickname' => $message->nickname,
        ]);
    }

    public function updateNickname(UpdateChatNicknameRequest $request, ChatRoom $room): JsonResponse
    {
        $nickname = trim($request->string('nickname'));

        $room->assertNicknameAllowed($nickname);
        ChatNickname::set($request, $nickname);

        return response()->json(['nickname' => $nickname]);
    }

    /** The room's presence in the camelCase the Vue page reads. */
    private function presence(ChatRoom $room): array
    {
        $presence = $room->presence();

        return [
            'members' => array_map(fn (array $member) => [
                'nickname' => $member['nickname'],
                'lastSentAt' => $member['last_sent_at']->toJSON(),
            ], $presence['members']),
            'onlineCount' => $presence['online_count'],
            'windowMinutes' => $presence['window_minutes'],
        ];
    }
}
