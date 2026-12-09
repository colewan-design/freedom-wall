<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SubmissionCommentVote extends Model
{
    protected $fillable = ['submission_comment_id', 'voter_token', 'value'];

    protected $casts = [
        'value' => 'integer',
    ];

    public function comment(): BelongsTo
    {
        return $this->belongsTo(SubmissionComment::class, 'submission_comment_id');
    }
}
