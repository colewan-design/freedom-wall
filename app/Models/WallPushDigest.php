<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One "new posts on the wall" push, or the starting line before the first.
 * covered_until is how far the announced approvals reach; the next digest
 * picks up after it. A table rather than the cache, because a deploy clears
 * the cache and would either repeat a digest or skip one.
 */
class WallPushDigest extends Model
{
    protected $fillable = ['covered_until', 'post_count'];

    protected $casts = [
        'covered_until' => 'datetime',
        'post_count' => 'integer',
    ];
}
