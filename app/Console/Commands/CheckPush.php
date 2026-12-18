<?php

namespace App\Console\Commands;

use App\Services\Push\WallPush;
use Illuminate\Console\Command;

/**
 * Proves the FCM service account works without notifying anyone: FCM checks
 * the message and the credentials, then drops it (validate_only).
 */
class CheckPush extends Command
{
    protected $signature = 'push:check';

    protected $description = 'Check the FCM credentials with a message that is never delivered';

    public function handle(WallPush $push): int
    {
        if (! $push->enabled()) {
            $this->error('Push is off: set FCM_CREDENTIALS in .env to the service-account JSON\'s absolute path (readable by PHP), then config:cache.');

            return self::FAILURE;
        }

        if (! $push->check()) {
            $this->error('FCM refused the check. The reason is in storage/logs/laravel.log.');

            return self::FAILURE;
        }

        $this->info('FCM accepted the credentials. Nothing was delivered.');

        return self::SUCCESS;
    }
}
