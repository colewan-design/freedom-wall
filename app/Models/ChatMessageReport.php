<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Someone flagged a chat message for a moderator. Like the forum's reports: one open report per reader per message. */
class ChatMessageReport extends Model
{
    /** The forum's reasons, so the app shows one list for both. */
    public const REASONS = ThreadReport::REASONS;

    public $timestamps = false;

    protected $fillable = ['chat_message_id', 'reason', 'reporter_token', 'ip_hash'];

    protected $casts = [
        'created_at' => 'datetime',
    ];

    public function message(): BelongsTo
    {
        return $this->belongsTo(ChatMessage::class, 'chat_message_id');
    }

    public function scopeOpen(Builder $query): void
    {
        $query->where('status', 'open');
    }
}
