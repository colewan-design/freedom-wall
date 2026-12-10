<?php

namespace App\Http\Controllers;

use App\Models\AppRelease;
use App\Services\VisitCounter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Serves the Android APKs. The website is the app's store, so these two routes
 * are how the app reaches every phone: the in-app updater downloads from the
 * versioned one, and a browser can take the unversioned one for the newest
 * stable build.
 */
class AppDownloadController extends Controller
{
    /** The in-app updater names itself in its User-Agent (AppContainer.userAgent). */
    private const UPDATER_AGENT_PREFIX = 'FreedomWall-Android/';

    /** /app: the download page, with the newest stable build and how to install it. */
    public function page(): Response
    {
        $release = AppRelease::latestFor(AppRelease::CHANNEL_STABLE);

        return Inertia::render('App/Index', [
            'release' => $release === null ? null : [
                'versionName' => $release->version_name,
                'versionCode' => $release->version_code,
                'sizeBytes' => $release->size_bytes,
                'sha256' => $release->sha256,
                'notes' => $release->notes,
                'publishedAt' => $release->published_at?->toIso8601String(),
                'downloadUrl' => route('app.download.version', $release->version_code),
            ],
            'downloads' => AppRelease::totalDownloads(),
            'certificateSha256' => config('mobile.signing_certificate_sha256'),
        ]);
    }

    /** /app/download: always the newest stable build, so the link never goes stale. */
    public function latest(): RedirectResponse
    {
        $release = AppRelease::latestFor(AppRelease::CHANNEL_STABLE);

        abort_if($release === null, 404);

        // A redirect rather than the file itself, so the bytes are only ever
        // served from a URL whose content never changes.
        return redirect()->route('app.download.version', $release->version_code);
    }

    public function show(Request $request, int $versionCode): BinaryFileResponse
    {
        $release = AppRelease::query()
            ->where('version_code', $versionCode)
            ->whereNotNull('published_at')
            ->first();

        $disk = Storage::disk(AppRelease::DISK);

        abort_if($release === null || ! $disk->exists($release->path), 404);

        if ($this->countsAsDownload($request)) {
            $column = $this->isUpdater($request) ? 'update_count' : 'download_count';
            AppRelease::query()->whereKey($release->getKey())->increment($column);
        }

        // A file response, like PublicMediaController: streamed from disk and
        // able to answer Range requests, which is what lets a dropped
        // download on campus data resume instead of starting over.
        return response()->download($disk->path($release->path), $release->downloadName(), [
            'Content-Type' => 'application/vnd.android.package-archive',
            // A version code always means the same bytes.
            'Cache-Control' => 'public, max-age=31536000, immutable',
        ]);
    }

    private function countsAsDownload(Request $request): bool
    {
        // A HEAD asks for the size, not the file.
        if ($request->isMethod('HEAD')) {
            return false;
        }

        // A resumed download asks for the rest with a Range header; count only
        // the request that starts from the first byte.
        $range = (string) $request->header('Range');
        if ($range !== '' && ! str_starts_with($range, 'bytes=0-')) {
            return false;
        }

        // Link unfurlers and crawlers fetch the file too, and they aren't people.
        return $this->isUpdater($request) || ! VisitCounter::isAutomated($request->userAgent());
    }

    private function isUpdater(Request $request): bool
    {
        return str_starts_with((string) $request->userAgent(), self::UPDATER_AGENT_PREFIX);
    }
}
