<?php

namespace App\Console\Commands;

use App\Models\AppRelease;
use App\Services\Push\WallPush;
use Illuminate\Console\Command;

/**
 * Sends "a new version is out" again for a published build, e.g. after the
 * push at publish time failed. Phones already on that build stay quiet.
 */
class PushAppRelease extends Command
{
    protected $signature = 'push:release {code? : The versionCode; defaults to the newest stable build}';

    protected $description = 'Push an already published Android build to the phones on its channel';

    public function handle(WallPush $push): int
    {
        $code = $this->argument('code');
        $release = $code !== null
            ? AppRelease::query()->where('version_code', (int) $code)->whereNotNull('published_at')->first()
            : AppRelease::latestFor(AppRelease::CHANNEL_STABLE);

        if ($release === null) {
            $this->error('No published build '.($code !== null ? "with version code {$code}." : 'on stable.'));

            return self::FAILURE;
        }

        return PublishAppRelease::reportPush($this, $push, $release) ? self::SUCCESS : self::FAILURE;
    }
}
