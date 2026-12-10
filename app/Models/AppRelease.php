<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A published build of the Android app.
 *
 * The website is the app's store: there is no Play listing, so these rows are
 * the only way an installed copy learns that a newer one exists.
 */
class AppRelease extends Model
{
    public const CHANNEL_STABLE = 'stable';

    public const CHANNEL_BETA = 'beta';

    public const CHANNELS = [self::CHANNEL_STABLE, self::CHANNEL_BETA];

    /** The disk the APKs live on: storage/app/releases, never public/. */
    public const DISK = 'releases';

    protected $fillable = [
        'version_code',
        'version_name',
        'channel',
        'path',
        'sha256',
        'size_bytes',
        'notes',
        'published_at',
    ];

    protected $casts = [
        'version_code' => 'integer',
        'size_bytes' => 'integer',
        'download_count' => 'integer',
        'update_count' => 'integer',
        'published_at' => 'datetime',
    ];

    /**
     * The newest build a phone on [channel] should be offered. Beta testers
     * see stable builds too: a stable release newer than the last beta is
     * still an update for them.
     */
    public static function latestFor(string $channel): ?self
    {
        return self::query()
            ->when(
                $channel !== self::CHANNEL_BETA,
                fn (Builder $query) => $query->where('channel', self::CHANNEL_STABLE),
            )
            ->whereNotNull('published_at')
            ->orderByDesc('version_code')
            ->first();
    }

    /** Browser downloads of every published build: the count /app shows. */
    public static function totalDownloads(): int
    {
        return (int) self::query()->whereNotNull('published_at')->sum('download_count');
    }

    /** What the phone's "save as" shows, e.g. freedom-wall-0.2.0.apk. */
    public function downloadName(): string
    {
        return 'freedom-wall-'.$this->version_name.'.apk';
    }
}
