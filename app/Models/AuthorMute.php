<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One reader has stopped seeing one author's comments, replies and chat
 * messages. Both are anonymous tokens; the author is never told.
 */
class AuthorMute extends Model
{
    public $timestamps = false;

    protected $fillable = ['muter_token', 'author_token'];

    /**
     * Mutes [authorToken] for [muterToken]. False when there's nobody to mute:
     * your own writing, or a chat message from before authors were recorded.
     */
    public static function mute(string $muterToken, ?string $authorToken): bool
    {
        if ($authorToken === null || $authorToken === '' || $authorToken === $muterToken) {
            return false;
        }

        self::query()->firstOrCreate(['muter_token' => $muterToken, 'author_token' => $authorToken]);

        return true;
    }

    /** @return list<string> */
    public static function tokensMutedBy(string $muterToken): array
    {
        return self::query()->where('muter_token', $muterToken)->pluck('author_token')->all();
    }
}
