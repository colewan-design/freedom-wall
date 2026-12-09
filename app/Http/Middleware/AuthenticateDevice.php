<?php

namespace App\Http\Middleware;

use App\Models\MobileDevice;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets a request through only when it carries the id and key a phone got from
 * the Turnstile check-in. Everything an app request writes is then tied to
 * that phone the way the website ties it to a browser.
 *
 * An unknown phone gets a 401 with `code: device_unregistered`, which tells
 * the app to forget its credentials and check in again.
 */
class AuthenticateDevice
{
    public const DEVICE_HEADER = 'X-FW-Device';

    public const KEY_HEADER = 'X-FW-Device-Key';

    public function handle(Request $request, Closure $next): Response
    {
        $id = trim((string) $request->header(self::DEVICE_HEADER, ''));
        $key = (string) $request->header(self::KEY_HEADER, '');

        $device = Str::isUuid($id) && $key !== ''
            ? MobileDevice::query()->where('device_id', $id)->first()
            : null;

        if (! $device || ! $device->matchesKey($key)) {
            return response()->json([
                'message' => 'This phone needs to check in again.',
                'code' => 'device_unregistered',
            ], 401);
        }

        $device->markSeen(MobileDevice::versionCodeFrom($request->userAgent()));
        $request->attributes->set(MobileDevice::REQUEST_ATTRIBUTE, $device);

        return $next($request);
    }
}
