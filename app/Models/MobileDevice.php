<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * An installed copy of the Android app that has passed the Turnstile check-in.
 *
 * On the website a visitor is a browser: a cookie for votes and comments, the
 * session for the forum and the chat nickname. In the app the phone's device
 * record plays all of those parts, so every rule written against "this
 * browser" (one vote per post, "this comment is yours") holds for a phone too.
 */
class MobileDevice extends Model
{
    /** Where AuthenticateDevice leaves the device for the rest of the request. */
    public const REQUEST_ATTRIBUTE = 'mobile_device';

    /** last_seen_at is a rough signal; writing it on every poll would be waste. */
    private const SEEN_RESOLUTION_MINUTES = 10;

    protected $fillable = ['device_id', 'key_hash', 'app_version_code', 'chat_nickname', 'ip_hash', 'last_seen_at'];

    protected $hidden = ['key_hash', 'push_token'];

    protected $casts = [
        'app_version_code' => 'integer',
        'last_seen_at' => 'datetime',
        'moderator_paired_at' => 'datetime',
    ];

    /** The admin this phone moderates for, once paired from the dashboard. */
    public function moderator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'moderator_user_id');
    }

    /** Paired, and the person it was paired to is still an admin. */
    public function isModerator(): bool
    {
        return $this->moderator_user_id !== null && $this->moderator?->role === 'admin';
    }

    /** Back to an ordinary phone: no moderation, no alerts, no stored push token. */
    public function unpair(): void
    {
        $this->forceFill(['moderator_user_id' => null, 'moderator_paired_at' => null, 'push_token' => null])->save();
    }

    /** The device that signed this request, or null on the website. */
    public static function current(Request $request): ?self
    {
        $device = $request->attributes->get(self::REQUEST_ATTRIBUTE);

        return $device instanceof self ? $device : null;
    }

    /**
     * Creates a device and returns it with its key. The key is shown this once
     * and never stored.
     *
     * @return array{0: self, 1: string}
     */
    public static function register(?string $ipHash, ?int $versionCode): array
    {
        $key = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');

        $device = self::create([
            'device_id' => (string) Str::uuid(),
            'key_hash' => self::hashKey($key),
            'app_version_code' => $versionCode,
            'ip_hash' => $ipHash,
            'last_seen_at' => now(),
        ]);

        return [$device, $key];
    }

    public static function hashKey(string $key): string
    {
        return hash('sha256', $key);
    }

    public function matchesKey(string $key): bool
    {
        return hash_equals($this->key_hash, self::hashKey($key));
    }

    /**
     * The token this phone writes under wherever the website writes a browser
     * token: votes, comments, replies, reports. The prefix lets a moderator
     * tell app traffic from web traffic without identifying anyone.
     */
    public function visitorToken(): string
    {
        return 'app:'.$this->device_id;
    }

    public function markSeen(?int $versionCode): void
    {
        $stale = $this->last_seen_at === null
            || $this->last_seen_at->lt(now()->subMinutes(self::SEEN_RESOLUTION_MINUTES));
        $newVersion = $versionCode !== null && $versionCode !== $this->app_version_code;

        if ($stale || $newVersion) {
            $this->forceFill([
                'last_seen_at' => now(),
                'app_version_code' => $versionCode ?? $this->app_version_code,
            ])->saveQuietly();
        }
    }

    /** Reads the version code out of `FreedomWall-Android/1.0 (1; Android 14)`. */
    public static function versionCodeFrom(?string $userAgent): ?int
    {
        return preg_match('#^FreedomWall-Android/\S+ \((\d+);#', (string) $userAgent, $matches) === 1
            ? (int) $matches[1]
            : null;
    }
}
