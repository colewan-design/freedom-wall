<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\MobileDevice;
use App\Services\IpHasher;
use App\Services\TurnstileService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The app's one-time check-in. On the website every post solves a Turnstile
 * challenge; the app solves one when it is installed (on /app/challenge, in a
 * WebView) and trades the token here for an id and key it sends from then on.
 * That makes a new identity cost a solve, which is what gives the per-phone
 * rate limits and mutes their meaning.
 */
class DeviceController extends ApiController
{
    public function store(Request $request, TurnstileService $turnstile, IpHasher $ipHasher): JsonResponse
    {
        $request->validate([
            'turnstile_token' => ['nullable', 'string', 'max:4096'],
        ]);

        // With no secret configured (local development) this passes, the same
        // way the website's form does.
        if (! $turnstile->verify($request->input('turnstile_token'), (string) $request->ip())) {
            throw ValidationException::withMessages([
                'turnstile_token' => "The check didn't go through. Please try again.",
            ]);
        }

        [$device, $key] = MobileDevice::register(
            $ipHasher->hash((string) $request->ip()),
            MobileDevice::versionCodeFrom($request->userAgent()),
        );

        return $this->data([
            'device_id' => $device->device_id,
            'device_key' => $key,
        ], 201);
    }
}
