<?php

namespace App\Services;

use App\Models\MobileDevice;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Who is on the other end of the forum. Nobody signs in there, so a visitor is
 * a token kept in their session: enough to mark their own posts back to them
 * and to stop one person voting on the same reply twice. It is not an account,
 * and clearing cookies makes someone a new visitor. In the app, the phone's
 * device plays the same part.
 */
class ForumVisitor
{
    private const SESSION_KEY = 'thread_visitor';

    public static function token(Request $request): string
    {
        if ($device = MobileDevice::current($request)) {
            return $device->visitorToken();
        }

        if ($request->session()->has(self::SESSION_KEY)) {
            return (string) $request->session()->get(self::SESSION_KEY);
        }

        $token = (string) Str::uuid();
        $request->session()->put(self::SESSION_KEY, $token);

        return $token;
    }
}
