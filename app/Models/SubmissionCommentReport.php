<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SubmissionCommentReport extends Model
{
    /**
     * What a reader can say is wrong. The same list the forum offers, so a
     * reader meets one set of choices wherever they press Report.
     */
    public const REASONS = ThreadReport::REASONS;

    /** Filed by the risk check rather than a reader; never offered in the UI. */
    public const AUTO_HELD = 'auto-held';

    public $timestamps = false;

    protected $fillable = ['submission_comment_id', 'reason', 'reporter_token', 'ip_hash'];

    protected $casts = [
        'created_at' => 'datetime',
    ];

    public function comment(): BelongsTo
    {
        return $this->belongsTo(SubmissionComment::class, 'submission_comment_id');
    }

    public function scopeOpen(Builder $query): void
    {
        $query->where('status', 'open');
    }
}
