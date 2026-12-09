<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One reader has stopped seeing one author's comments and replies. Both are
 * anonymous tokens; the author is never told.
 */
class AuthorMute extends Model
{
    public $timestamps = false;

    protected $fillable = ['muter_token', 'author_token'];

    /** @return list<string> */
    public static function tokensMutedBy(string $muterToken): array
    {
        return self::query()->where('muter_token', $muterToken)->pluck('author_token')->all();
    }
}
