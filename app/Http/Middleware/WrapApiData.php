<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets the app's moderator routes reuse the dashboard's moderation
 * controllers as they are: their JSON goes out in /api/v1's `data` envelope,
 * and their `error` messages come back under `message`, where the app reads
 * them.
 */
class WrapApiData
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! $response instanceof JsonResponse) {
            return $response;
        }

        $payload = $response->getData(true);

        if ($response->isSuccessful()) {
            $response->setData(['data' => $payload]);
        } elseif (is_array($payload) && isset($payload['error']) && ! isset($payload['message'])) {
            $response->setData(['message' => $payload['error']] + $payload);
        }

        return $response;
    }
}
