<?php

namespace App\Support;

use App\Models\MobileDevice;
use Illuminate\Http\Request;

/**
 * Who a rate limit counts against: the session on the website, the device in
 * the app. API requests carry no session, so a limiter that asked for one
 * would throw before the controller ever ran.
 */
final class ClientKey
{
    public static function for(Request $request): string
    {
        if ($device = MobileDevice::current($request)) {
            return 'device:'.$device->device_id;
        }

        return 'session:'.($request->hasSession() ? $request->session()->getId() : 'none');
    }
}
