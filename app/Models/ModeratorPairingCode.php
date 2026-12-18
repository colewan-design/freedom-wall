<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * A six-digit code an admin makes in the dashboard to turn one phone into a
 * moderator phone. Stored only as a hash, good for ten minutes, used once.
 */
class ModeratorPairingCode extends Model
{
    public const LIFETIME_MINUTES = 10;

    public $timestamps = false;

    protected $fillable = ['user_id', 'code_hash', 'expires_at'];

    protected $casts = [
        'expires_at' => 'datetime',
        'used_at' => 'datetime',
        'created_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * A fresh code for [user]; any code they made earlier and didn't use stops
     * working, so only the newest one on screen pairs a phone.
     *
     * @return array{0: string, 1: self} the code (shown once) and its row
     */
    public static function issueFor(User $user): array
    {
        self::query()->where('user_id', $user->id)->whereNull('used_at')->delete();

        $code = str_pad((string) random_int(0, 999_999), 6, '0', STR_PAD_LEFT);
        $row = self::query()->create([
            'user_id' => $user->id,
            'code_hash' => self::hash($code),
            'expires_at' => now()->addMinutes(self::LIFETIME_MINUTES),
        ]);

        return [$code, $row];
    }

    /**
     * Pairs [device] with the admin who made [code], or returns null when the
     * code is wrong, spent, expired or its maker is no longer an admin.
     */
    public static function redeem(string $code, MobileDevice $device): ?User
    {
        $code = preg_replace('/\D/', '', $code) ?? '';
        if (strlen($code) !== 6) {
            return null;
        }

        return DB::transaction(function () use ($code, $device) {
            $row = self::query()
                ->where('code_hash', self::hash($code))
                ->whereNull('used_at')
                ->where('expires_at', '>', now())
                ->lockForUpdate()
                ->first();

            $user = $row?->user;
            if ($user === null || $user->role !== 'admin') {
                return null;
            }

            $row->forceFill(['used_at' => now()])->save();
            $device->forceFill([
                'moderator_user_id' => $user->id,
                'moderator_paired_at' => now(),
            ])->save();

            return $user;
        });
    }

    private static function hash(string $code): string
    {
        return hash('sha256', $code);
    }
}
