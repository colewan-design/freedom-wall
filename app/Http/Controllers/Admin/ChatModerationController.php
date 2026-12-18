<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ChatMessage;
use App\Models\ChatMessageReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Takedown for the chat room. Messages go out as they're typed, so like the
 * forum the queue is what people reported afterwards. Hiding flips a status
 * and never deletes, so a wrong call can be put back.
 */
class ChatModerationController extends Controller
{
    public function reports(Request $request): JsonResponse
    {
        $limit = min(50, max(1, (int) $request->query('limit', 10)));

        $reports = ChatMessageReport::query()
            ->open()
            ->with('message:id,nickname,content,status,sent_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();

        return response()->json([
            'items' => $reports->map(fn (ChatMessageReport $report) => [
                'id' => $report->id,
                'reason' => $report->reason,
                'created_at' => $report->created_at,
                'message' => $report->message?->only(['id', 'nickname', 'content', 'status', 'sent_at']),
            ])->all(),
            'openCount' => ChatMessageReport::query()->open()->count(),
        ]);
    }

    public function hide(ChatMessage $message): JsonResponse
    {
        return $this->setStatus($message, 'hidden');
    }

    /** Puts a hidden message back, or lets a reported one stand: either way its reports close. */
    public function restore(ChatMessage $message): JsonResponse
    {
        return $this->setStatus($message, 'visible');
    }

    public function resolve(ChatMessageReport $report): JsonResponse
    {
        $report->forceFill(['status' => 'resolved'])->save();

        return response()->json(['status' => 'resolved']);
    }

    /** Acting on a message closes every open report against it; the moderator has seen it. */
    private function setStatus(ChatMessage $message, string $status): JsonResponse
    {
        $message->forceFill(['status' => $status])->save();

        ChatMessageReport::query()->open()->where('chat_message_id', $message->id)->update(['status' => 'resolved']);

        return response()->json(['status' => $status]);
    }
}
