<?php

namespace Tests\Feature\Api;

use App\Models\ChatMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ChatApiTest extends TestCase
{
    use RefreshDatabase;
    use UsesApiDevice;

    public function test_the_room_loads_with_history_presence_and_a_nickname_kept_on_the_phone(): void
    {
        ChatMessage::create(['nickname' => 'AmberCloud12', 'content' => 'Anyone at the library?', 'ip_hash' => 'h']);

        [$device, $headers] = $this->phone();

        $response = $this->getJson('/api/v1/chat/messages', $headers)
            ->assertOk()
            ->assertJsonPath('data.items.0.content', 'Anyone at the library?')
            ->assertJsonPath('data.stats.total_messages', 1)
            ->assertJsonPath('data.stats.poll_seconds', 4)
            ->assertJsonStructure(['data' => ['presence' => ['members', 'online_count', 'window_minutes']]]);

        $nickname = $response->json('data.nickname');
        $this->assertMatchesRegularExpression('/^[A-Za-z]+\d{2}$/', $nickname);
        $this->assertSame($nickname, $device->refresh()->chat_nickname);

        // The same phone keeps its name on the next poll.
        $this->getJson('/api/v1/chat/messages', $headers)->assertJsonPath('data.nickname', $nickname);
    }

    public function test_polling_returns_only_what_the_phone_has_not_seen(): void
    {
        $old = ChatMessage::create(['nickname' => 'A', 'content' => 'old', 'ip_hash' => 'h']);
        ChatMessage::create(['nickname' => 'B', 'content' => 'new', 'ip_hash' => 'h']);

        $this->getJson('/api/v1/chat/messages?after='.$old->id, $this->phoneHeaders())
            ->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.content', 'new');
    }

    public function test_a_phone_sends_under_its_nickname_and_can_rename_itself(): void
    {
        [$device, $headers] = $this->phone();

        $this->putJson('/api/v1/chat/nickname', ['nickname' => 'SilverOtter7'], $headers)
            ->assertOk()
            ->assertJsonPath('data.nickname', 'SilverOtter7');

        $response = $this->postJson('/api/v1/chat/messages', ['content' => '  Hello room  '], $headers)
            ->assertCreated()
            ->assertJsonPath('data.item.nickname', 'SilverOtter7')
            ->assertJsonPath('data.item.content', 'Hello room');

        // The app's model needs a real time on the sender's own copy.
        $this->assertNotNull($response->json('data.item.sent_at'));
        $this->assertSame('SilverOtter7', $device->refresh()->chat_nickname);
    }

    public function test_bad_nicknames_and_blocked_messages_are_refused(): void
    {
        $headers = $this->phoneHeaders();

        $this->putJson('/api/v1/chat/nickname', ['nickname' => 'no spaces!'], $headers)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('nickname');

        $this->postJson('/api/v1/chat/messages', ['content' => 'gago kayong lahat'], $headers)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('content');

        $this->postJson('/api/v1/chat/messages', ['content' => str_repeat('a', 501)], $headers)
            ->assertUnprocessable();

        $this->assertSame(0, ChatMessage::query()->count());
    }
}
