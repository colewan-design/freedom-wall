<?php

namespace App\Console\Commands;

use App\Services\Push\WallPush;
use Illuminate\Console\Command;

/** Runs every minute from the scheduler; WallPush decides whether anything is due. */
class SendWallDigest extends Command
{
    protected $signature = 'push:wall-digest';

    protected $description = 'Push "new posts on the wall" to the Android app, batched';

    public function handle(WallPush $push): int
    {
        $this->line($push->sendWallDigest());

        return self::SUCCESS;
    }
}
