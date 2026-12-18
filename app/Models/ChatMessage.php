<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ChatMessage extends Model
{
    public $timestamps = false;

    protected $fillable = ['nickname', 'content', 'ip_hash', 'author_token'];

    // Never sent to a browser or a phone: the token is what mutes match on,
    // and handing it out would let anyone track one person across the room.
    protected $hidden = ['author_token', 'ip_hash'];

    protected $casts = [
        'sent_at' => 'datetime',
    ];

    public function reports(): HasMany
    {
        return $this->hasMany(ChatMessageReport::class);
    }

    public function scopeNewestFirst(Builder $query): void
    {
        $query->orderByDesc('id');
    }

    /** Not taken down by a moderator. */
    public function scopeVisible(Builder $query): void
    {
        $query->where('status', 'visible');
    }

    public function isVisible(): bool
    {
        return ($this->status ?? 'visible') === 'visible';
    }
}
