<?php

namespace App\Console\Commands;

use App\Models\AppRelease;
use App\Services\Push\WallPush;
use Illuminate\Console\Command;
use Illuminate\Http\File;
use Illuminate\Support\Facades\Storage;
use ZipArchive;

/**
 * Publishes a signed APK so installed copies of the app offer it as an update.
 *
 * Build and sign on the machine that holds the keystore, scp the APK here, then:
 *
 *     php artisan app:publish-release /tmp/app-release.apk --code=2 --name=0.2.0 \
 *         --channel=beta --notes="Comments load faster."
 *
 * --code and --name are the versionCode and versionName in the app's
 * build.gradle.kts (Gradle also writes them to output-metadata.json beside the
 * APK). Run it again with the same APK and --channel=stable to promote a beta
 * build; the bytes behind a published code never change, because phones check
 * the download against the hash stored here.
 *
 * Publishing (or moving a build to another channel) also pushes "a new version
 * is out" to phones on that channel, unless --no-push. `push:release` resends.
 */
class PublishAppRelease extends Command
{
    protected $signature = 'app:publish-release
                            {apk : Path to the signed release APK}
                            {--code= : The build\'s versionCode}
                            {--name= : The build\'s versionName, e.g. 0.2.0}
                            {--channel=beta : stable, or beta for testers only}
                            {--notes= : What\'s new, shown in the app\'s update sheet}
                            {--no-push : Publish quietly, without telling phones by push}';

    protected $description = 'Publish an Android APK as an in-app update';

    /** A real build is megabytes; anything this small is an error page or a typo. */
    private const MIN_APK_BYTES = 100 * 1024;

    private const MAX_NOTES_LENGTH = 2000;

    public function handle(WallPush $push): int
    {
        $apk = (string) $this->argument('apk');
        $code = filter_var($this->option('code'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $name = trim((string) $this->option('name'));
        $channel = (string) $this->option('channel');
        $notes = trim((string) $this->option('notes'));

        $problem = match (true) {
            ! is_file($apk) || ! is_readable($apk) => "No readable file at {$apk}.",
            $code === false => '--code must be the build\'s versionCode, a whole number of at least 1.',
            $name === '' || mb_strlen($name) > 40 => '--name must be the build\'s versionName, e.g. 0.2.0.',
            ! in_array($channel, AppRelease::CHANNELS, true) => '--channel must be stable or beta.',
            mb_strlen($notes) > self::MAX_NOTES_LENGTH => 'Keep --notes under '.self::MAX_NOTES_LENGTH.' characters.',
            default => $this->apkProblem($apk),
        };

        if ($problem !== null) {
            $this->error($problem);

            return self::FAILURE;
        }

        $sha256 = hash_file('sha256', $apk);
        $existing = AppRelease::query()->where('version_code', $code)->first();

        if ($existing !== null) {
            return $this->republish($existing, $sha256, $channel, $notes, $push);
        }

        $disk = Storage::disk(AppRelease::DISK);
        $path = $disk->putFileAs('', new File($apk), "freedom-wall-{$code}.apk");

        if ($path === false) {
            $this->error('Could not copy the APK into '.$disk->path('').'.');

            return self::FAILURE;
        }

        $release = AppRelease::query()->create([
            'version_code' => $code,
            'version_name' => $name,
            'channel' => $channel,
            'path' => $path,
            'sha256' => $sha256,
            'size_bytes' => filesize($apk),
            'notes' => $notes !== '' ? $notes : null,
            'published_at' => now(),
        ]);

        $this->info("Published {$release->version_name} ({$release->version_code}) to {$channel}.");
        $this->line('SHA-256 '.$sha256);
        $this->line('Download '.route('app.download.version', $release->version_code));

        if (! $this->option('no-push')) {
            self::reportPush($this, $push, $release);
        }

        return self::SUCCESS;
    }

    /**
     * Pushes "a new version is out" to the release's channel and says how it
     * went. A failed push doesn't fail the publish: phones still find the
     * build on their own check within six hours, or the next time they open.
     */
    public static function reportPush(Command $command, WallPush $push, AppRelease $release): bool
    {
        $topic = WallPush::updatesTopic($release->channel);

        if (! $push->enabled()) {
            $command->warn("No push sent: FCM_CREDENTIALS isn't set. Phones will find {$release->version_name} on their own check.");

            return false;
        }

        if (! $push->announceRelease($release)) {
            $command->warn("The push to {$topic} failed (see storage/logs/laravel.log). Retry with: php artisan push:release {$release->version_code}");

            return false;
        }

        $command->info("Pushed to {$topic}.");

        return true;
    }

    /**
     * Same code again: allowed only for the same bytes, to move the build to
     * another channel or reword its notes. Different bytes under a published
     * code would fail every phone's hash check, so that needs a new code.
     */
    private function republish(AppRelease $release, string $sha256, string $channel, string $notes, WallPush $push): int
    {
        if (! hash_equals($release->sha256, $sha256)) {
            $this->error(
                "Version code {$release->version_code} is already published with a different APK. ".
                'Bump versionCode in build.gradle.kts and build again.'
            );

            return self::FAILURE;
        }

        $moved = $release->channel !== $channel;
        $release->channel = $channel;
        if ($notes !== '') {
            $release->notes = $notes;
        }
        $release->save();

        $this->info("{$release->version_name} ({$release->version_code}) is now on {$channel}.");

        // A promotion is news to the phones on the new channel; reworded notes aren't.
        if ($moved && ! $this->option('no-push')) {
            self::reportPush($this, $push, $release);
        }

        return self::SUCCESS;
    }

    /** Catches the wrong file before any phone downloads it. */
    private function apkProblem(string $apk): ?string
    {
        if (filesize($apk) < self::MIN_APK_BYTES) {
            return "{$apk} is too small to be an APK.";
        }

        $handle = fopen($apk, 'rb');
        $magic = $handle === false ? '' : (string) fread($handle, 4);
        if ($handle !== false) {
            fclose($handle);
        }

        if ($magic !== "PK\x03\x04") {
            return "{$apk} is not an APK (it isn't a zip archive).";
        }

        // Without the zip extension the magic bytes above are as far as it goes.
        if (class_exists(ZipArchive::class)) {
            $zip = new ZipArchive;
            $opened = $zip->open($apk) === true;
            $hasManifest = $opened && $zip->locateName('AndroidManifest.xml') !== false;
            if ($opened) {
                $zip->close();
            }

            if (! $hasManifest) {
                return "{$apk} is a zip archive but not an APK (no AndroidManifest.xml).";
            }
        }

        return null;
    }
}
