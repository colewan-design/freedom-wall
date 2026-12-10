<?php

namespace Tests\Feature\Api;

use App\Models\AppRelease;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;
use ZipArchive;

class AppReleaseTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(AppRelease::DISK);
    }

    public function test_latest_is_null_until_something_is_published(): void
    {
        $this->getJson('/api/v1/app/latest')
            ->assertOk()
            ->assertExactJson(['data' => null]);
    }

    public function test_stable_phones_only_see_stable_builds_and_testers_see_both(): void
    {
        $this->release(3, 'stable');
        $this->release(4, 'beta');

        $this->getJson('/api/v1/app/latest?channel=stable')
            ->assertOk()
            ->assertJsonPath('data.version_code', 3)
            ->assertJsonPath('data.channel', 'stable');

        $this->getJson('/api/v1/app/latest?channel=beta')
            ->assertOk()
            ->assertJsonPath('data.version_code', 4);

        // A stable release newer than the last beta is an update for testers too.
        $this->release(5, 'stable');
        $this->getJson('/api/v1/app/latest?channel=beta')->assertJsonPath('data.version_code', 5);

        // Anything that isn't "beta" is the stable channel.
        $this->getJson('/api/v1/app/latest?channel=nightly')->assertJsonPath('data.version_code', 5);
    }

    public function test_the_manifest_carries_what_the_phone_needs_to_verify_and_install(): void
    {
        config(['mobile.min_version_code' => 2]);
        $release = $this->release(7, 'stable', notes: 'Faster comments.');

        $this->getJson('/api/v1/app/latest')
            ->assertOk()
            ->assertJsonPath('data.version_name', '0.7.0')
            ->assertJsonPath('data.apk_url', route('app.download.version', 7))
            ->assertJsonPath('data.sha256', $release->sha256)
            ->assertJsonPath('data.size_bytes', $release->size_bytes)
            ->assertJsonPath('data.notes', 'Faster comments.')
            ->assertJsonPath('data.min_version_code', 2);
    }

    public function test_the_download_streams_the_apk_and_counts_it(): void
    {
        $release = $this->release(2, 'stable');

        $response = $this->get('/app/download/2')->assertOk();

        $this->assertSame('application/vnd.android.package-archive', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('freedom-wall-0.2.0.apk', (string) $response->headers->get('Content-Disposition'));
        $this->assertSame(1, $release->fresh()->download_count);

        // Resuming a dropped download is the same download.
        $this->get('/app/download/2', ['Range' => 'bytes=1000-'])->assertStatus(206);
        $this->assertSame(1, $release->fresh()->download_count);
    }

    public function test_updater_downloads_are_counted_apart_from_installs(): void
    {
        $release = $this->release(2, 'stable');

        $this->withHeader('User-Agent', 'FreedomWall-Android/0.1.0 (1; Android 14)')
            ->get('/app/download/2')
            ->assertOk();

        $release->refresh();
        $this->assertSame(0, $release->download_count);
        $this->assertSame(1, $release->update_count);
    }

    public function test_bots_and_size_checks_are_not_counted(): void
    {
        $release = $this->release(2, 'stable');

        // A link preview in a group chat fetches the file too.
        $this->withHeader('User-Agent', 'facebookexternalhit/1.1')->get('/app/download/2')->assertOk();
        $this->withHeader('User-Agent', '')->get('/app/download/2')->assertOk();
        $this->call('HEAD', '/app/download/2')->assertOk();

        $release->refresh();
        $this->assertSame(0, $release->download_count);
        $this->assertSame(0, $release->update_count);
    }

    public function test_the_app_page_offers_the_newest_stable_build_with_its_download_count(): void
    {
        config(['mobile.signing_certificate_sha256' => 'AA:BB']);
        $this->release(2, 'stable')->forceFill(['download_count' => 40, 'update_count' => 9])->save();
        $this->release(3, 'stable', notes: 'Faster comments.')->forceFill(['download_count' => 2])->save();
        $this->release(4, 'beta')->forceFill(['download_count' => 1])->save();

        $this->get('/app')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('App/Index')
                ->where('release.versionName', '0.3.0')
                ->where('release.notes', 'Faster comments.')
                ->where('release.downloadUrl', route('app.download.version', 3))
                // Installs from the site, every build and channel; updates aren't installs.
                ->where('downloads', 43)
                ->where('certificateSha256', 'AA:BB'));
    }

    public function test_the_app_page_works_before_anything_is_published(): void
    {
        $this->get('/app')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('App/Index')
                ->where('release', null)
                ->where('downloads', 0));
    }

    public function test_admins_see_downloads_and_updates_per_build(): void
    {
        $this->release(2, 'stable')->forceFill(['download_count' => 40, 'update_count' => 9])->save();
        $this->release(3, 'beta')->forceFill(['download_count' => 2, 'update_count' => 5])->save();

        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->getJson('/admin/app-releases')
            ->assertOk()
            ->assertJsonPath('downloads', 42)
            ->assertJsonPath('updates', 14)
            ->assertJsonPath('releases.0.versionCode', 3)
            ->assertJsonPath('releases.0.channel', 'beta')
            ->assertJsonPath('releases.1.downloads', 40)
            ->assertJsonPath('releases.1.updates', 9);

        $this->actingAs(User::factory()->create())->getJson('/admin/app-releases')->assertForbidden();
    }

    public function test_the_bare_download_link_goes_to_the_newest_stable_build(): void
    {
        $this->release(2, 'stable');
        $this->release(3, 'beta');

        $this->get('/app/download')->assertRedirect(route('app.download.version', 2));
    }

    public function test_an_unknown_or_missing_build_is_not_found(): void
    {
        $this->get('/app/download')->assertNotFound();
        $this->get('/app/download/99')->assertNotFound();

        // A row whose file has gone (a botched copy, a cleaned-up disk).
        $this->release(4, 'stable', writeFile: false);
        $this->get('/app/download/4')->assertNotFound();
    }

    public function test_publishing_copies_the_apk_hashes_it_and_offers_it(): void
    {
        $apk = $this->fakeApk();

        $this->artisan('app:publish-release', [
            'apk' => $apk,
            '--code' => 2,
            '--name' => '0.2.0',
            '--channel' => 'stable',
            '--notes' => 'First update.',
        ])->assertSuccessful();

        $release = AppRelease::query()->sole();
        $this->assertSame(hash_file('sha256', $apk), $release->sha256);
        $this->assertSame(filesize($apk), $release->size_bytes);
        $this->assertSame('First update.', $release->notes);
        Storage::disk(AppRelease::DISK)->assertExists($release->path);

        $this->getJson('/api/v1/app/latest')->assertJsonPath('data.version_code', 2);
    }

    public function test_a_beta_build_is_promoted_by_publishing_the_same_apk_again(): void
    {
        $apk = $this->fakeApk();

        $this->artisan('app:publish-release', ['apk' => $apk, '--code' => 2, '--name' => '0.2.0'])->assertSuccessful();
        $this->getJson('/api/v1/app/latest')->assertExactJson(['data' => null]);

        $this->artisan('app:publish-release', ['apk' => $apk, '--code' => 2, '--name' => '0.2.0', '--channel' => 'stable'])
            ->assertSuccessful();

        $this->assertSame(1, AppRelease::query()->count());
        $this->getJson('/api/v1/app/latest')->assertJsonPath('data.version_code', 2);
    }

    public function test_different_bytes_never_replace_a_published_version_code(): void
    {
        $this->artisan('app:publish-release', ['apk' => $this->fakeApk(), '--code' => 2, '--name' => '0.2.0'])
            ->assertSuccessful();
        $original = AppRelease::query()->sole()->sha256;

        $this->artisan('app:publish-release', ['apk' => $this->fakeApk(), '--code' => 2, '--name' => '0.2.0'])
            ->expectsOutputToContain('Bump versionCode')
            ->assertFailed();

        $this->assertSame($original, AppRelease::query()->sole()->sha256);
    }

    public function test_publishing_refuses_files_that_are_not_apks(): void
    {
        $notZip = tempnam(sys_get_temp_dir(), 'fw');
        file_put_contents($notZip, str_repeat('<html>not found</html>', 10000));

        $this->artisan('app:publish-release', ['apk' => $notZip, '--code' => 2, '--name' => '0.2.0'])
            ->expectsOutputToContain('not an APK')
            ->assertFailed();

        $zipWithoutManifest = $this->fakeApk(withManifest: false);
        $this->artisan('app:publish-release', ['apk' => $zipWithoutManifest, '--code' => 2, '--name' => '0.2.0'])
            ->expectsOutputToContain('no AndroidManifest.xml')
            ->assertFailed();

        $this->artisan('app:publish-release', ['apk' => $this->fakeApk(), '--code' => 'two', '--name' => '0.2.0'])
            ->assertFailed();
        $this->artisan('app:publish-release', ['apk' => $this->fakeApk(), '--code' => 2, '--name' => '0.2.0', '--channel' => 'alpha'])
            ->assertFailed();

        $this->assertSame(0, AppRelease::query()->count());
    }

    private function release(int $code, string $channel, ?string $notes = null, bool $writeFile = true): AppRelease
    {
        $path = "freedom-wall-{$code}.apk";
        $bytes = "PK\x03\x04".random_bytes(4096);
        if ($writeFile) {
            Storage::disk(AppRelease::DISK)->put($path, $bytes);
        }

        return AppRelease::query()->create([
            'version_code' => $code,
            'version_name' => "0.{$code}.0",
            'channel' => $channel,
            'path' => $path,
            'sha256' => hash('sha256', $bytes),
            'size_bytes' => strlen($bytes),
            'notes' => $notes,
            'published_at' => now(),
        ]);
    }

    /** A zip shaped like an APK: an AndroidManifest.xml entry and enough bulk to pass the size check. */
    private function fakeApk(bool $withManifest = true): string
    {
        $path = tempnam(sys_get_temp_dir(), 'fw').'.apk';

        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        if ($withManifest) {
            $zip->addFromString('AndroidManifest.xml', 'binary manifest');
        }
        // Random bytes don't compress, so the archive stays above the size floor.
        $zip->addFromString('classes.dex', random_bytes(150 * 1024));
        $zip->close();

        return $path;
    }
}
