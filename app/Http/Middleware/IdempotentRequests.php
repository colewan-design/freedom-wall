<?php

namespace App\Http\Middleware;

use App\Models\MobileDevice;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * A POST that repeats an `Idempotency-Key` gets the first answer back instead
 * of running again. The app sends one key per draft and reuses it when a
 * request times out, so a retry over a bad connection can never post the same
 * thing twice.
 *
 * Only successes are remembered: a 422 should be checked again once the
 * person has fixed what was wrong.
 */
class IdempotentRequests
{
    public const HEADER = 'Idempotency-Key';

    private const REMEMBER_HOURS = 24;

    public function handle(Request $request, Closure $next): Response
    {
        $key = trim((string) $request->header(self::HEADER, ''));

        if (! $request->isMethod('POST') || $key === '' || strlen($key) > 128) {
            return $next($request);
        }

        $owner = MobileDevice::current($request)?->device_id ?? 'ip:'.$request->ip();
        $cacheKey = 'idempotency:'.hash('sha256', $owner.'|'.$request->path().'|'.$key);

        $stored = Cache::get($cacheKey);

        if (is_array($stored)) {
            return response($stored['body'], $stored['status'], [
                'Content-Type' => $stored['type'],
                'Idempotent-Replayed' => 'true',
            ]);
        }

        $response = $next($request);

        if ($response->isSuccessful()) {
            Cache::put($cacheKey, [
                'status' => $response->getStatusCode(),
                'body' => $response->getContent(),
                'type' => $response->headers->get('Content-Type', 'application/json'),
            ], now()->addHours(self::REMEMBER_HOURS));
        }

        return $response;
    }
}
