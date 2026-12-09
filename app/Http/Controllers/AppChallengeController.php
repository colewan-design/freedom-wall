<?php

namespace App\Http\Controllers;

use Illuminate\Contracts\View\View;

/**
 * The bare page the Android app opens in a WebView on first launch. It shows
 * the Turnstile widget and hands the token to the app through
 * `window.FreedomWallApp.onToken`, which the app trades for a device id and
 * key at POST /api/v1/devices.
 */
class AppChallengeController extends Controller
{
    public function __invoke(): View
    {
        return view('app.challenge', [
            'siteKey' => config('services.turnstile.site_key'),
        ]);
    }
}
