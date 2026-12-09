<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A reader's report against a live wall post. */
class SubmissionReport extends Model
{
    /** The same choices comments and threads offer. */
    public const REASONS = ThreadReport::REASONS;

    public $timestamps = false;

    protected $fillable = ['submission_id', 'reason', 'reporter_token', 'ip_hash'];

    protected $casts = [
        'created_at' => 'datetime',
    ];

    public function submission(): BelongsTo
    {
        return $this->belongsTo(Submission::class);
    }

    public function scopeOpen(Builder $query): void
    {
        $query->where('status', 'open');
    }
}
