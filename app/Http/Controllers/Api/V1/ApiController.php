<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

/** Every /api/v1 success wraps its payload in `data`; lists add `meta`. */
abstract class ApiController extends Controller
{
    /** @param array<string, mixed>|null $meta */
    protected function data(mixed $data, int $status = 200, ?array $meta = null): JsonResponse
    {
        $body = ['data' => $data];

        if ($meta !== null) {
            $body['meta'] = $meta;
        }

        return response()->json($body, $status);
    }
}
