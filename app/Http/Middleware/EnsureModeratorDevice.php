<?php

namespace App\Http\Middleware;

use App\Models\MobileDevice;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets through only a phone paired as a moderator from the dashboard, whose
 * admin is still an admin. Runs after AuthenticateDevice. Anything else gets
 * a 403 with `code: not_moderator`, which tells the app to drop its
 * moderator screens.
 */
class EnsureModeratorDevice
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! MobileDevice::current($request)?->isModerator()) {
            return response()->json([
                'message' => 'This phone is not paired as a moderator.',
                'code' => 'not_moderator',
            ], 403);
        }

        return $next($request);
    }
}
