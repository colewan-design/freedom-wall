<?php

namespace Tests\Feature\Api;

use App\Models\MobileDevice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DeviceApiTest extends TestCase
{
    use RefreshDatabase;
    use UsesApiDevice;

    public function test_config_is_open_and_carries_the_wall_rules(): void
    {
        $this->getJson('/api/v1/config')
            ->assertOk()
            ->assertJsonPath('data.categories.0', 'confessions')
            ->assertJsonPath('data.report_reasons.0', 'harassment')
            ->assertJsonPath('data.rules.0.title', 'Be respectful.')
            ->assertJsonPath('data.media.max_attachments', 4)
            ->assertJsonPath('data.max_comment_length', 2000)
            ->assertJsonPath('data.min_version_code', 1)
            ->assertJsonStructure(['data' => ['support' => ['message', 'lines']]]);
    }

    public function test_a_phone_checks_in_with_a_turnstile_token_and_only_the_key_hash_is_kept(): void
    {
        config(['services.turnstile.secret' => 'secret']);
        Http::fake(['challenges.cloudflare.com/*' => Http::response(['success' => true])]);

        $response = $this->postJson('/api/v1/devices', ['turnstile_token' => 'token'], [
            'User-Agent' => 'FreedomWall-Android/1.0.0 (3; Android 9)',
        ])->assertCreated();

        $id = $response->json('data.device_id');
        $key = $response->json('data.device_key');

        $device = MobileDevice::query()->where('device_id', $id)->sole();
        $this->assertSame(hash('sha256', $key), $device->key_hash);
        $this->assertSame(3, $device->app_version_code);

        // The new credentials open the device-only endpoints.
        $this->getJson('/api/v1/wall', ['X-FW-Device' => $id, 'X-FW-Device-Key' => $key])->assertOk();
    }

    public function test_a_failed_turnstile_check_registers_nothing(): void
    {
        config(['services.turnstile.secret' => 'secret']);
        Http::fake(['challenges.cloudflare.com/*' => Http::response(['success' => false])]);

        $this->postJson('/api/v1/devices', ['turnstile_token' => 'forged'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('turnstile_token');

        $this->assertSame(0, MobileDevice::query()->count());
    }

    public function test_an_unknown_phone_or_a_wrong_key_is_told_to_check_in_again(): void
    {
        [$device] = $this->phone();

        $this->getJson('/api/v1/wall')
            ->assertUnauthorized()
            ->assertJsonPath('code', 'device_unregistered');

        $this->getJson('/api/v1/wall', ['X-FW-Device' => $device->device_id, 'X-FW-Device-Key' => 'wrong'])
            ->assertUnauthorized()
            ->assertJsonPath('code', 'device_unregistered');
    }

    public function test_a_missing_record_reads_as_words_not_a_model_name(): void
    {
        $this->getJson('/api/v1/wall/999', $this->phoneHeaders())
            ->assertNotFound()
            ->assertExactJson(['message' => "That isn't here any more."]);
    }

    public function test_the_check_in_page_hands_the_token_to_the_app(): void
    {
        $this->get('/app/challenge')
            ->assertOk()
            ->assertSee('FreedomWallApp', false)
            ->assertSee('One quick check');
    }
}
