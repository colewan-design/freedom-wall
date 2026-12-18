<?php

namespace Tests\Feature\Push;

use App\Models\AppRelease;
use App\Models\Submission;
use App\Models\User;
use App\Models\WallPushDigest;
use App\Services\Push\FcmClient;
use App\Services\Push\WallPush;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use ZipArchive;

class WallPushTest extends TestCase
{
    use RefreshDatabase;

    private string $publicKey;

    /** What the fake FCM answers; a test flips it to simulate an outage. */
    private int $fcmStatus = 200;

    protected function setUp(): void
    {
        parent::setUp();

        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $privatePem);
        $this->publicKey = openssl_pkey_get_details($key)['key'];

        $path = tempnam(sys_get_temp_dir(), 'fcm').'.json';
        file_put_contents($path, json_encode([
            'type' => 'service_account',
            'project_id' => 'freedom-wall-test',
            'client_email' => 'push@freedom-wall-test.iam.gserviceaccount.com',
            'private_key' => $privatePem,
        ]));

        $this->useCredentials($path);

        // One closure for the whole test: a later Http::fake() would not
        // override an earlier stub, so outages flip $fcmStatus instead.
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), 'oauth2.googleapis.com')) {
                return Http::response(['access_token' => 'test-token', 'expires_in' => 3600]);
            }

            return $this->fcmStatus === 200
                ? Http::response(['name' => 'projects/freedom-wall-test/messages/1'])
                : Http::response(['error' => ['message' => 'Internal error']], $this->fcmStatus);
        });
    }

    private function useCredentials(?string $path): void
    {
        config(['mobile.push.credentials' => $path]);
        $this->app->forgetInstance(FcmClient::class);
        $this->app->forgetInstance(WallPush::class);
    }

    private function fakeGoogle(int $fcmStatus = 200): void
    {
        $this->fcmStatus = $fcmStatus;
    }

    /** @return list<array<string, mixed>> the FCM messages sent, in order */
    private function sentMessages(): array
    {
        return Http::recorded()
            ->filter(fn ($pair) => str_contains($pair[0]->url(), 'fcm.googleapis.com'))
            ->map(fn ($pair) => $pair[0]->data()['message'])
            ->values()
            ->all();
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin']);
    }

    private function submission(string $content, string $status = 'pending', ?string $receiptHash = null, ?Carbon $reviewedAt = null): Submission
    {
        return Submission::query()->forceCreate([
            'content' => $content,
            'status' => $status,
            'submitted_at' => now(),
            'reviewed_at' => $reviewedAt,
            'ip_hash' => hash('sha256', $content),
            'receipt_hash' => $receiptHash,
        ]);
    }

    // --- "Your post is live" -----------------------------------------------------

    public function test_approving_an_app_post_pushes_to_its_receipt_topic(): void
    {
        $hash = hash('sha256', 'the-receipt');
        $post = $this->submission('hello from the app #rant', receiptHash: $hash);

        $this->actingAs($this->admin())->postJson(route('admin.submissions.approve', $post))->assertOk();

        $messages = $this->sentMessages();
        $this->assertCount(1, $messages);
        $this->assertSame('post-'.$hash, $messages[0]['topic']);
        $this->assertSame(['type' => 'post_live', 'receipt_hash' => $hash, 'post_id' => (string) $post->id], $messages[0]['data']);
        $this->assertSame('high', $messages[0]['android']['priority']);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://fcm.googleapis.com/v1/projects/freedom-wall-test/messages:send'
            && $request->hasHeader('Authorization', 'Bearer test-token'));
    }

    public function test_the_oauth_assertion_is_a_jwt_signed_with_the_service_account_key(): void
    {
        $post = $this->submission('signed #rant', receiptHash: hash('sha256', 'r'));
        $this->actingAs($this->admin())->postJson(route('admin.submissions.approve', $post))->assertOk();

        $tokenRequest = Http::recorded()->first(fn ($pair) => str_contains($pair[0]->url(), 'oauth2.googleapis.com'))[0];
        $this->assertSame('urn:ietf:params:oauth:grant-type:jwt-bearer', $tokenRequest['grant_type']);

        [$header, $claims, $signature] = explode('.', $tokenRequest['assertion']);
        $decode = fn (string $part) => base64_decode(strtr($part, '-_', '+/'));

        $this->assertSame(1, openssl_verify("{$header}.{$claims}", $decode($signature), $this->publicKey, OPENSSL_ALGO_SHA256));
        $this->assertSame(['alg' => 'RS256', 'typ' => 'JWT'], json_decode($decode($header), true));
        $payload = json_decode($decode($claims), true);
        $this->assertSame('push@freedom-wall-test.iam.gserviceaccount.com', $payload['iss']);
        $this->assertSame('https://www.googleapis.com/auth/firebase.messaging', $payload['scope']);
        $this->assertSame('https://oauth2.googleapis.com/token', $payload['aud']);
        $this->assertSame(3600, $payload['exp'] - $payload['iat']);
    }

    public function test_a_post_from_the_website_has_no_topic_and_sends_nothing(): void
    {
        $post = $this->submission('hello from a browser #rant');

        $this->actingAs($this->admin())->postJson(route('admin.submissions.approve', $post))->assertOk();

        Http::assertNothingSent();
    }

    public function test_rejecting_sends_nothing(): void
    {
        $post = $this->submission('not today #rant', receiptHash: hash('sha256', 'r'));

        $this->actingAs($this->admin())->postJson(route('admin.submissions.reject', $post), ['reason' => 'spam'])->assertOk();

        Http::assertNothingSent();
    }

    public function test_approve_all_pushes_each_app_post_once_on_one_token(): void
    {
        $first = $this->submission('one #rant', receiptHash: hash('sha256', 'a'));
        $second = $this->submission('two #kilig', receiptHash: hash('sha256', 'b'));
        $this->submission('from the web #rant');

        $this->actingAs($this->admin())->postJson(route('admin.submissions.approveAll'))->assertOk();

        $topics = collect($this->sentMessages())->pluck('topic')->sort()->values()->all();
        $this->assertSame(collect(['post-'.$first->receipt_hash, 'post-'.$second->receipt_hash])->sort()->values()->all(), $topics);
        Http::assertSentCount(3); // one OAuth token, reused for both messages
    }

    public function test_nothing_is_sent_without_credentials(): void
    {
        $this->useCredentials(null);
        $post = $this->submission('quiet #rant', receiptHash: hash('sha256', 'r'));

        $this->actingAs($this->admin())->postJson(route('admin.submissions.approve', $post))->assertOk();

        Http::assertNothingSent();
        $this->assertSame('approved', $post->refresh()->status);
    }

    public function test_an_fcm_outage_never_fails_the_approval(): void
    {
        $this->fakeGoogle(fcmStatus: 500);
        $post = $this->submission('still approved #rant', receiptHash: hash('sha256', 'r'));

        $this->actingAs($this->admin())->postJson(route('admin.submissions.approve', $post))->assertOk();

        $this->assertSame('approved', $post->refresh()->status);
    }

    // --- "New posts on the wall" -------------------------------------------------

    public function test_the_first_digest_only_marks_where_to_start(): void
    {
        $this->submission('old news #rant', 'approved', reviewedAt: now()->subDay());

        $this->artisan('push:wall-digest')->assertSuccessful();

        $this->assertSame([], $this->sentMessages());
        $this->assertSame(0, WallPushDigest::query()->sole()->post_count);
    }

    public function test_posts_approved_since_the_last_digest_go_out_in_one_message(): void
    {
        $this->travelTo(Carbon::parse('2026-12-18 08:00:00'));
        $this->artisan('push:wall-digest');

        $this->submission('first one #rant', 'approved', reviewedAt: now()->addMinute());
        $this->submission('second one #kilig', 'approved', reviewedAt: now()->addMinutes(2));
        $newest = $this->submission("Who else heard the\nfire drill?  #rant", 'approved', reviewedAt: now()->addMinutes(3));
        $this->submission('still pending #rant');

        $this->travelTo(Carbon::parse('2026-12-18 08:05:00'));
        $this->artisan('push:wall-digest')->assertSuccessful();

        $messages = $this->sentMessages();
        $this->assertCount(1, $messages);
        $this->assertSame('wall', $messages[0]['topic']);
        $this->assertSame([
            'type' => 'wall_posts',
            'count' => '3',
            'post_id' => (string) $newest->id,
            'post_ids' => implode(',', [$newest->id, $newest->id - 1, $newest->id - 2]),
            'tags' => 'rant,kilig',
            'excerpt' => 'Who else heard the fire drill?',
        ], $messages[0]['data']);
        $this->assertSame(['priority' => 'high', 'ttl' => '21600s', 'collapse_key' => 'wall'], $messages[0]['android']);

        // Nothing new: nothing sent.
        $this->travelTo(Carbon::parse('2026-12-18 08:30:00'));
        $this->artisan('push:wall-digest');
        $this->assertCount(1, $this->sentMessages());
    }

    public function test_a_post_approved_right_after_a_digest_goes_out_on_the_next_run(): void
    {
        $this->travelTo(Carbon::parse('2026-12-18 08:00:00'));
        $this->artisan('push:wall-digest');
        $this->submission('one #rant', 'approved', reviewedAt: now()->addMinute());
        $this->travelTo(Carbon::parse('2026-12-18 08:03:00'));
        $this->artisan('push:wall-digest');
        $this->assertCount(1, $this->sentMessages());

        $late = $this->submission('two #rant', 'approved', reviewedAt: Carbon::parse('2026-12-18 08:03:10'));

        $this->travelTo(Carbon::parse('2026-12-18 08:04:30'));
        $this->artisan('push:wall-digest');
        $messages = $this->sentMessages();
        $this->assertCount(2, $messages, 'no waiting period between digests');
        $this->assertSame('1', $messages[1]['data']['count']);
        $this->assertSame((string) $late->id, $messages[1]['data']['post_id']);
    }

    public function test_approve_all_announces_the_batch_at_once_and_the_scheduler_leaves_it(): void
    {
        $this->travelTo(Carbon::parse('2026-12-18 08:00:00'));
        $this->artisan('push:wall-digest');

        $this->travelTo(Carbon::parse('2026-12-18 08:10:00'));
        $this->submission('one #rant');
        $this->submission('two #kilig');
        $this->submission('three #rant');

        $this->actingAs($this->admin())->postJson(route('admin.submissions.approveAll'))->assertOk();

        $messages = $this->sentMessages();
        $this->assertCount(1, $messages, 'one push for the batch, sent with the approval');
        $this->assertSame('wall', $messages[0]['topic']);
        $this->assertSame('3', $messages[0]['data']['count']);

        $this->travelTo(Carbon::parse('2026-12-18 08:12:00'));
        $this->artisan('push:wall-digest');
        $this->assertCount(1, $this->sentMessages(), 'the scheduled run does not repeat it');
    }

    public function test_approving_one_post_announces_it_at_once(): void
    {
        $this->travelTo(Carbon::parse('2026-12-18 08:00:00'));
        $this->artisan('push:wall-digest');

        $this->travelTo(Carbon::parse('2026-12-18 08:10:00'));
        $post = $this->submission('Who else heard the fire drill? #rant');

        $this->actingAs($this->admin())->postJson(route('admin.submissions.approve', $post))->assertOk();

        $messages = $this->sentMessages();
        $this->assertCount(1, $messages);
        $this->assertSame('wall', $messages[0]['topic']);
        $this->assertSame('1', $messages[0]['data']['count']);
        $this->assertSame((string) $post->id, $messages[0]['data']['post_id']);
    }

    public function test_posts_approved_in_the_last_minute_wait_for_the_next_run(): void
    {
        $this->travelTo(Carbon::parse('2026-12-18 08:00:00'));
        $this->artisan('push:wall-digest');

        $this->travelTo(Carbon::parse('2026-12-18 08:10:00'));
        $this->submission('just now #rant', 'approved', reviewedAt: now()->subSeconds(20));
        $this->artisan('push:wall-digest');
        $this->assertSame([], $this->sentMessages());

        $this->travelTo(Carbon::parse('2026-12-18 08:11:00'));
        $this->artisan('push:wall-digest');
        $this->assertCount(1, $this->sentMessages());
    }

    public function test_hidden_again_or_rejected_posts_are_not_announced(): void
    {
        $this->travelTo(Carbon::parse('2026-12-18 08:00:00'));
        $this->artisan('push:wall-digest');
        $this->submission('was approved, then taken down #rant', 'rejected', reviewedAt: now()->addMinute());

        $this->travelTo(Carbon::parse('2026-12-18 08:05:00'));
        $this->artisan('push:wall-digest');

        $this->assertSame([], $this->sentMessages());
    }

    public function test_a_failed_digest_is_tried_again_next_minute(): void
    {
        $this->travelTo(Carbon::parse('2026-12-18 08:00:00'));
        $this->artisan('push:wall-digest');
        $this->submission('one #rant', 'approved', reviewedAt: now()->addMinute());

        $this->fakeGoogle(fcmStatus: 500);
        $this->travelTo(Carbon::parse('2026-12-18 08:05:00'));
        $this->artisan('push:wall-digest');
        $this->assertSame(1, WallPushDigest::query()->count(), 'a failure records nothing');

        $this->fakeGoogle();
        $this->travelTo(Carbon::parse('2026-12-18 08:06:00'));
        $this->artisan('push:wall-digest');
        $this->assertSame(1, WallPushDigest::query()->latest('id')->first()->post_count);
    }

    public function test_the_digest_is_silent_without_credentials(): void
    {
        $this->useCredentials(null);

        $this->artisan('push:wall-digest')->expectsOutput('Push is not configured.')->assertSuccessful();

        $this->assertSame(0, WallPushDigest::query()->count());
    }

    public function test_excerpts_drop_the_trailing_hashtag_and_stay_short(): void
    {
        $this->assertSame('Tama na', WallPush::excerpt("Tama na\n\n#rant"));
        $this->assertSame('#kilig is in the middle', WallPush::excerpt('#kilig is in the middle'));
        $this->assertSame(121, mb_strlen(WallPush::excerpt(str_repeat('a', 300).' #rant')));
        $this->assertSame('rant', WallPush::hashtag("text\n\n#Rant"));
        $this->assertNull(WallPush::hashtag('edited, tag removed'));
    }

    // --- App updates -------------------------------------------------------------

    public function test_publishing_a_build_pushes_to_its_channel_and_a_promotion_pushes_again(): void
    {
        Storage::fake(AppRelease::DISK);
        $apk = $this->fakeApk();

        $this->artisan('app:publish-release', ['apk' => $apk, '--code' => 4, '--name' => '0.3.0'])
            ->expectsOutput('Pushed to updates-beta.')
            ->assertSuccessful();

        $this->artisan('app:publish-release', ['apk' => $apk, '--code' => 4, '--name' => '0.3.0', '--channel' => 'stable'])
            ->expectsOutput('Pushed to updates-stable.')
            ->assertSuccessful();

        $messages = $this->sentMessages();
        $this->assertSame(['updates-beta', 'updates-stable'], array_column($messages, 'topic'));
        $this->assertSame(
            ['type' => 'app_update', 'version_code' => '4', 'version_name' => '0.3.0', 'channel' => 'stable'],
            $messages[1]['data'],
        );
        $this->assertSame('app_update', $messages[1]['android']['collapse_key']);
        $this->assertSame('high', $messages[1]['android']['priority']);
    }

    public function test_rewording_notes_or_no_push_publishes_quietly(): void
    {
        Storage::fake(AppRelease::DISK);
        $apk = $this->fakeApk();

        $this->artisan('app:publish-release', ['apk' => $apk, '--code' => 4, '--name' => '0.3.0', '--channel' => 'stable', '--no-push' => true])
            ->assertSuccessful();
        $this->artisan('app:publish-release', ['apk' => $apk, '--code' => 4, '--name' => '0.3.0', '--channel' => 'stable', '--notes' => 'Reworded.'])
            ->assertSuccessful();

        $this->assertSame([], $this->sentMessages());
        $this->assertSame('Reworded.', AppRelease::query()->sole()->notes);
    }

    public function test_a_failed_release_push_still_publishes_and_says_how_to_retry(): void
    {
        Storage::fake(AppRelease::DISK);
        $this->fakeGoogle(fcmStatus: 500);

        $this->artisan('app:publish-release', ['apk' => $this->fakeApk(), '--code' => 4, '--name' => '0.3.0'])
            ->expectsOutputToContain('php artisan push:release 4')
            ->assertSuccessful();

        $this->assertSame(1, AppRelease::query()->count());
    }

    public function test_push_release_resends_a_published_build(): void
    {
        Storage::fake(AppRelease::DISK);
        $this->artisan('app:publish-release', ['apk' => $this->fakeApk(), '--code' => 4, '--name' => '0.3.0', '--channel' => 'stable', '--no-push' => true]);

        $this->artisan('push:release')->expectsOutput('Pushed to updates-stable.')->assertSuccessful();
        $this->artisan('push:release', ['code' => 99])->assertFailed();

        $this->assertCount(1, $this->sentMessages());
    }

    public function test_push_check_asks_fcm_to_validate_without_delivering(): void
    {
        $this->artisan('push:check')->assertSuccessful();

        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'messages:send')
            && $request->data()['validate_only'] === true);

        $this->useCredentials(null);
        $this->artisan('push:check')->assertFailed();
    }

    /** A zip shaped like an APK: an AndroidManifest.xml entry and enough bulk to pass the size check. */
    private function fakeApk(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'fw').'.apk';

        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('AndroidManifest.xml', 'binary manifest');
        $zip->addFromString('classes.dex', random_bytes(150 * 1024));
        $zip->close();

        return $path;
    }
}
