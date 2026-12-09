<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A comment under a wall post. Anonymous like the post itself: the author is
 * a browser token, not an account.
 *
 * Unlike the post, a comment goes live the moment it is written. The ones the
 * risk check is worried about are held back for a moderator instead (status
 * "held"), and readers can report the rest.
 */
class SubmissionComment extends Model
{
    /**
     * Deepest indent level, counting a top-level comment as 0 — so five
     * visible levels. Past this a reply becomes a sibling of the comment it
     * answers instead of indenting off the edge of a phone screen.
     */
    public const MAX_DEPTH = 4;

    public const MAX_BODY_LENGTH = 2000;

    public $timestamps = false;

    protected $fillable = ['submission_id', 'parent_id', 'depth', 'body', 'status', 'author_token', 'ip_hash'];

    protected $casts = [
        'created_at' => 'datetime',
        'depth' => 'integer',
    ];

    public function submission(): BelongsTo
    {
        return $this->belongsTo(Submission::class);
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function votes(): HasMany
    {
        return $this->hasMany(SubmissionCommentVote::class);
    }

    public function reports(): HasMany
    {
        return $this->hasMany(SubmissionCommentReport::class);
    }

    public function scopeVisible(Builder $query): void
    {
        $query->where('status', 'visible');
    }

    public function isVisible(): bool
    {
        return $this->status === 'visible';
    }
}
