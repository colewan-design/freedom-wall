<?php

namespace App\Services;

use App\Models\MobileDevice;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Str;

/**
 * Who is on the other end of the wall. Nobody signs in here, so a visitor is
 * a browser: a token in a year-long cookie, mirrored into the session so the
 * first response of a visit can use it before the cookie comes back.
 *
 * Post votes, comment votes and "this comment is yours" all read the same
 * token, so a browser is one person across all of them.
 *
 * Clearing cookies hands someone a fresh identity. The alternative — tying it
 * to the hashed IP — would stop that, but it would also let the first student
 * on the campus network speak for everyone behind it, so the cookie is the
 * honest trade.
 */
class WallVisitor
{
    public const COOKIE = 'fw_voter';

    private const SESSION_KEY = 'wall_voter';

    private const COOKIE_MINUTES = 60 * 24 * 365;

    public static function token(Request $request): string
    {
        // In the app the phone is the visitor; there is no cookie to set.
        if ($device = MobileDevice::current($request)) {
            return $device->visitorToken();
        }

        $token = (string) $request->cookie(self::COOKIE, '');

        if ($token === '') {
            $token = (string) $request->session()->get(self::SESSION_KEY, '');
        }

        if ($token === '') {
            $token = (string) Str::uuid();
        }

        $request->session()->put(self::SESSION_KEY, $token);
        Cookie::queue(self::COOKIE, $token, self::COOKIE_MINUTES);

        return $token;
    }
}
