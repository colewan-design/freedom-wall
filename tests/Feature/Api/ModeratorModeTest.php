<?php

namespace Tests\Feature\Api;

use App\Models\MobileDevice;
use App\Models\Submission;
use App\Models\Thread;
use App\Models\ThreadReport;
use App\Models\User;
use App\Services\Push\FcmClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Moderator phones: pairing from the dashboard, moderating in the app, and the urgent alerts. */
class ModeratorModeTest extends TestCase
{
    use RefreshDatabase;
    use UsesApiDevice;

    /** What the fake FCM answers for device sends: 200, or 404 for a dead token. */
    private int $fcmStatus = 200;

    protected function setUp(): void
    {
        parent::setUp();

        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $pem);
        $path = tempnam(sys_get_temp_dir(), 'fcm').'.json';
        file_put_contents($path, json_encode(['project_id' => 'fw-test', 'client_email' => 'push@fw-test.iam.gserviceaccount.com', 'private_key' => $pem]));
        config(['mobile.push.credentials' => $path]);
        $this->app->forgetInstance(FcmClient::class);

        Http::fake(function (Request $request) {
            if (str_contains($request->url(), 'oauth2.googleapis.com')) {
                return Http::response(['access_token' => 't', 'expires_in' => 3600]);
            }

            return $this->fcmStatus === 200
                ? Http::response(['name' => 'projects/fw-test/messages/1'])
                : Http::response(['error' => ['status' => 'NOT_FOUND', 'details' => [['errorCode' => 'UNREGISTERED']]]], 404);
        });
    }

    /** @return list<array<string, mixed>> */
    private function deviceMessages(): array
    {
        return Http::recorded()
            ->filter(fn ($pair) => str_contains($pair[0]->url(), 'messages:send') && isset($pair[0]->data()['message']['token']))
            ->map(fn ($pair) => $pair[0]->data()['message'])
            ->values()
            ->all();
    }

    private function admin(string $name = 'Kat'): User
    {
        return User::factory()->create(['role' => 'admin', 'name' => $name]);
    }

    /** @return array{0: MobileDevice, 1: array<string, string>} a phone already paired to [admin] */
    private function moderatorPhone(User $admin, ?string $token = 'token-a'): array
    {
        [$device, $headers] = $this->phone();
        $device->forceFill(['moderator_user_id' => $admin->id, 'moderator_paired_at' => now(), 'push_token' => $token])->save();

        return [$device, $headers];
    }

    // --- Pairing -----------------------------------------------------------------

    public function test_an_admin_makes_a_code_and_a_phone_pairs_with_it_once(): void
    {
        $admin = $this->admin();
        $code = $this->actingAs($admin)->postJson('/admin/moderator-phones/code')->assertOk()->json('code');
        $this->assertMatchesRegularExpression('/^\d{6}$/', $code);
        [$device, $headers] = $this->phone();

        $this->postJson('/api/v1/moderator/pair', ['code' => $code], $headers)
            ->assertOk()
            ->assertJsonPath('data.paired', true)
            ->assertJsonPath('data.name', 'Kat')
            ->assertJsonPath('data.rejection_reasons.0', 'bullying');
        $this->getJson('/api/v1/moderator', $headers)->assertJsonPath('data.paired', true);
        $this->assertTrue($device->refresh()->isModerator());

        // Used once: a second phone can't use it.
        $this->postJson('/api/v1/moderator/pair', ['code' => $code], $this->phoneHeaders())->assertUnprocessable();

        $this->actingAs($admin)->getJson('/admin/moderator-phones')
            ->assertOk()
            ->assertJsonPath('items.0.moderator', 'Kat')
            ->assertJsonPath('items.0.gets_alerts', false);
    }

    public function test_wrong_expired_or_orphaned_codes_do_not_pair(): void
    {
        $admin = $this->admin();
        $headers = $this->phoneHeaders();

        $this->postJson('/api/v1/moderator/pair', ['code' => '000000'], $headers)->assertUnprocessable();

        $expired = $this->actingAs($admin)->postJson('/admin/moderator-phones/code')->json('code');
        $this->travel(11)->minutes();
        $this->postJson('/api/v1/moderator/pair', ['code' => $expired], $headers)->assertUnprocessable();

        $demoted = $this->actingAs($admin)->postJson('/admin/moderator-phones/code')->json('code');
        $admin->forceFill(['role' => 'student'])->save();
        $this->postJson('/api/v1/moderator/pair', ['code' => $demoted], $headers)->assertUnprocessable();
    }

    public function test_a_new_code_replaces_the_last_unused_one(): void
    {
        $admin = $this->admin();
        $first = $this->actingAs($admin)->postJson('/admin/moderator-phones/code')->json('code');
        $this->actingAs($admin)->postJson('/admin/moderator-phones/code');

        $this->postJson('/api/v1/moderator/pair', ['code' => $first], $this->phoneHeaders())->assertUnprocessable();
    }

    public function test_guessing_codes_is_rate_limited(): void
    {
        $headers = $this->phoneHeaders();

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/moderator/pair', ['code' => sprintf('%06d', $i)], $headers)->assertUnprocessable();
        }

        $this->postJson('/api/v1/moderator/pair', ['code' => '123456'], $headers)->assertStatus(429);
    }

    public function test_only_admins_make_codes_or_see_phones(): void
    {
        $student = User::factory()->create();

        $this->actingAs($student)->postJson('/admin/moderator-phones/code')->assertForbidden();
        $this->actingAs($student)->getJson('/admin/moderator-phones')->assertForbidden();
    }

    // --- Moderating from the app -------------------------------------------------

    public function test_ordinary_phones_are_refused(): void
    {
        $headers = $this->phoneHeaders();

        $this->getJson('/api/v1/moderator/queue', $headers)->assertForbidden()->assertJsonPath('code', 'not_moderator');
        $this->putJson('/api/v1/moderator/push-token', ['token' => 'x'], $headers)->assertForbidden();
        $this->getJson('/api/v1/moderator/reports/chat', $headers)->assertForbidden();
        $this->getJson('/api/v1/moderator', $headers)->assertOk()->assertJsonPath('data.paired', false);
    }

    public function test_the_queue_is_worst_first_with_evidence_and_nothing_that_identifies_anyone(): void
    {
        [, $headers] = $this->moderatorPhone($this->admin());
        $calm = $this->pending('Is the library open?', 0, null);
        $flagged = $this->pending('pagod na ako sa buhay', 80, ['self_harm' => ['pagod na ako sa buhay']], 'receipt-hash');

        $items = $this->getJson('/api/v1/moderator/queue', $headers)
            ->assertOk()
            ->assertJsonPath('data.total', 2)
            ->json('data.items');

        $this->assertSame([$flagged->id, $calm->id], array_column($items, 'id'));
        $this->assertSame('high', $items[0]['risk_level']);
        $this->assertSame(['pagod na ako sa buhay'], $items[0]['risk_flags']['self_harm']);
        $this->assertTrue($items[0]['from_app']);
        $this->assertArrayNotHasKey('ip_hash', $items[0]);
        $this->assertArrayNotHasKey('receipt_hash', $items[0]);
    }

    public function test_a_moderator_phone_approves_and_rejects_by_the_dashboards_rules(): void
    {
        [, $headers] = $this->moderatorPhone($this->admin());
        $first = $this->pending('Good morning, campus #rant', 0, null);
        $second = $this->pending('Buy followers now', 0, null);

        $this->postJson("/api/v1/moderator/submissions/{$first->id}/approve", [], $headers)
            ->assertOk()
            ->assertJsonPath('data.status', 'approved');
        $this->assertSame('approved', $first->refresh()->status);

        $this->postJson("/api/v1/moderator/submissions/{$first->id}/approve", [], $headers)
            ->assertStatus(400)
            ->assertJsonPath('message', 'Submission has already been reviewed');

        $this->postJson("/api/v1/moderator/submissions/{$second->id}/reject", ['reason' => 'spam'], $headers)
            ->assertOk()
            ->assertJsonPath('data.status', 'rejected');
        $this->assertSame('spam', $second->refresh()->rejection_reason);
    }

    public function test_report_queues_and_their_actions_come_in_the_data_envelope(): void
    {
        [, $headers] = $this->moderatorPhone($this->admin());
        $thread = Thread::create(['title' => 'Bad thread', 'body' => 'x', 'topic' => 'campus', 'author_token' => 'a', 'ip_hash' => 'h', 'last_activity_at' => now()]);
        ThreadReport::create(['thread_id' => $thread->id, 'reason' => 'spam', 'reporter_token' => 'r', 'ip_hash' => 'h']);

        $this->getJson('/api/v1/moderator/reports/threads', $headers)
            ->assertOk()
            ->assertJsonPath('data.items.0.thread.title', 'Bad thread')
            ->assertJsonPath('data.openCount', 1);
        foreach (['posts', 'comments', 'chat'] as $queue) {
            $this->getJson("/api/v1/moderator/reports/{$queue}", $headers)->assertOk()->assertJsonPath('data.openCount', 0);
        }

        $this->postJson("/api/v1/moderator/threads/{$thread->id}/hide", [], $headers)
            ->assertOk()
            ->assertJsonPath('data.status', 'hidden');
        $this->assertSame(0, ThreadReport::query()->open()->count());
    }

    public function test_only_a_moderator_phone_stores_a_push_token(): void
    {
        [$device, $headers] = $this->moderatorPhone($this->admin(), token: null);

        $this->putJson('/api/v1/moderator/push-token', ['token' => 'fresh-token'], $headers)->assertOk();

        $this->assertSame('fresh-token', $device->refresh()->push_token);
        $this->assertArrayNotHasKey('push_token', $device->toArray());
    }

    // --- Alerts ------------------------------------------------------------------

    public function test_a_self_harm_post_alerts_every_moderator_phone_without_its_text(): void
    {
        $admin = $this->admin();
        $this->moderatorPhone($admin, 'token-a');
        $this->moderatorPhone($this->admin('Lee'), 'token-b');
        $this->moderatorPhone($admin, null); // paired, but the app hasn't sent its token yet
        $this->phone(); // an ordinary phone

        $this->post('/submissions', ['content' => 'Pagod na ako sa buhay, gusto ko na mamatay', 'category' => 'confessions']);

        $messages = $this->deviceMessages();
        $this->assertEqualsCanonicalizing(['token-a', 'token-b'], array_column($messages, 'token'));
        $submission = Submission::query()->sole();
        $this->assertSame(['type' => 'moderation_alert', 'submission_id' => (string) $submission->id, 'reason' => 'self_harm'], $messages[0]['data']);
        $this->assertSame('high', $messages[0]['android']['priority']);
    }

    public function test_a_high_risk_post_alerts_and_a_quiet_one_does_not(): void
    {
        $this->moderatorPhone($this->admin());

        $this->post('/submissions', ['content' => 'Is the library open on Saturday?', 'category' => 'question']);
        $this->assertSame([], $this->deviceMessages());

        $this->post('/submissions', ['content' => 'Si Maria ang sinungaling, number niya 09171234567', 'category' => 'rant']);
        $messages = $this->deviceMessages();
        $this->assertCount(1, $messages);
        $this->assertSame('high_risk', $messages[0]['data']['reason']);
    }

    public function test_a_token_google_no_longer_knows_is_forgotten(): void
    {
        [$device] = $this->moderatorPhone($this->admin(), 'dead-token');
        $this->fcmStatus = 404;

        $this->post('/submissions', ['content' => 'gusto ko na mamatay', 'category' => 'confessions']);

        $this->assertNull($device->refresh()->push_token);
        $this->assertTrue($device->isModerator(), 'still a moderator; the app sends a new token');
    }

    // --- Ending it ---------------------------------------------------------------

    public function test_removing_a_phone_in_the_dashboard_ends_its_moderation_and_alerts(): void
    {
        $admin = $this->admin();
        [$device, $headers] = $this->moderatorPhone($admin);

        $this->actingAs($admin)->deleteJson("/admin/moderator-phones/{$device->id}")->assertOk();

        $device->refresh();
        $this->assertFalse($device->isModerator());
        $this->assertNull($device->push_token);
        $this->getJson('/api/v1/moderator/queue', $headers)->assertForbidden();
    }

    public function test_a_phone_can_unpair_itself(): void
    {
        [$device, $headers] = $this->moderatorPhone($this->admin());

        $this->postJson('/api/v1/moderator/unpair', [], $headers)->assertOk()->assertJsonPath('data.paired', false);

        $this->assertNull($device->refresh()->moderator_user_id);
    }

    /** @param array<string, list<string>>|null $flags */
    private function pending(string $content, int $score, ?array $flags, ?string $receiptHash = null): Submission
    {
        return Submission::query()->forceCreate([
            'content' => $content,
            'status' => 'pending',
            'submitted_at' => now(),
            'ip_hash' => 'ip-hash',
            'risk_score' => $score,
            'risk_flags' => $flags,
            'receipt_hash' => $receiptHash,
        ]);
    }
}
