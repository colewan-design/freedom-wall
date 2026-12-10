<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\AppRelease;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The update manifest: the newest published APK on the phone's channel.
 *
 * Open, like /config: a copy whose check-in is broken still has to be able to
 * find the build that fixes it. The app compares version_code integers, then
 * downloads apk_url and checks it against sha256 before installing.
 */
class AppReleaseController extends ApiController
{
    public function latest(Request $request): JsonResponse
    {
        $channel = $request->query('channel') === AppRelease::CHANNEL_BETA
            ? AppRelease::CHANNEL_BETA
            : AppRelease::CHANNEL_STABLE;

        $release = AppRelease::latestFor($channel);

        if ($release === null) {
            return $this->data(null);
        }

        return $this->data([
            'version_code' => $release->version_code,
            'version_name' => $release->version_name,
            'channel' => $release->channel,
            'apk_url' => route('app.download.version', $release->version_code),
            'sha256' => $release->sha256,
            'size_bytes' => $release->size_bytes,
            'notes' => $release->notes,
            'published_at' => $release->published_at?->toIso8601String(),
            'min_version_code' => (int) config('mobile.min_version_code', 1),
        ]);
    }
}
