<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AppRelease;
use Illuminate\Http\JsonResponse;

/**
 * The dashboard's "Android app" panel: how often each published APK has been
 * fetched. Browser downloads are people installing the app from /app; updates
 * are copies already installed fetching a new build through the in-app
 * updater. AppDownloadController keeps the two apart.
 */
class AppReleaseController extends Controller
{
    public function stats(): JsonResponse
    {
        $releases = AppRelease::query()
            ->whereNotNull('published_at')
            ->orderByDesc('version_code')
            ->get();

        return response()->json([
            'downloads' => (int) $releases->sum('download_count'),
            'updates' => (int) $releases->sum('update_count'),
            'releases' => $releases->map(fn (AppRelease $release) => [
                'versionCode' => $release->version_code,
                'versionName' => $release->version_name,
                'channel' => $release->channel,
                'sizeBytes' => $release->size_bytes,
                'publishedAt' => $release->published_at?->toIso8601String(),
                'downloads' => $release->download_count,
                'updates' => $release->update_count,
            ])->values(),
        ]);
    }
}
