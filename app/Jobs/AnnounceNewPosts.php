<?php

namespace App\Jobs;

use App\Services\Push\WallPush;
use Illuminate\Foundation\Bus\Dispatchable;

/**
 * "New posts on the wall", sent the moment a moderator approves (one post or
 * the whole queue) instead of on the scheduler's next pass. It runs after the
 * approve response, once the approval has committed, so it skips the settling
 * time the scheduled run waits out. The every-minute `push:wall-digest` stays
 * underneath for whatever this misses, such as an FCM outage.
 */
class AnnounceNewPosts
{
    use Dispatchable;

    public function handle(WallPush $push): void
    {
        $push->sendWallDigest(settle: false);
    }
}
