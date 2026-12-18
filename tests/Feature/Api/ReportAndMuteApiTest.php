<?php

namespace Tests\Feature\Api;

use App\Models\AuthorMute;
use App\Models\ChatMessage;
use App\Models\ChatMessageReport;
use App\Models\Thread;
use App\Models\ThreadReply;
use App\Models\ThreadReport;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Report and mute in threads and the chat room, from the app; and the chat queue moderators work through. */
class ReportAndMuteApiTest extends TestCase
{
    use RefreshDatabase;
    use UsesApiDevice;

    // --- Threads -----------------------------------------------------------------

    public function test_a_phone_reports_a_thread_and_a_reply_once_each(): void
    {
        $thread = $this->thread();
        $reply = $this->reply($thread, 'someone-else');
        $headers = $this->phoneHeaders();

        $this->postJson("/api/v1/threads/{$thread->id}/report", ['reason' => 'spam'], $headers)
            ->assertOk()
            ->assertJsonPath('data.reported', true);
        $this->postJson("/api/v1/thread-replies/{$reply->id}/report", ['reason' => 'harassment'], $headers)->assertOk();
        // Pressing it again is the same reader: still one open report.
        $this->postJson("/api/v1/thread-replies/{$reply->id}/report", ['reason' => 'harassment'], $headers)->assertOk();

        $this->assertSame(2, ThreadReport::query()->count());
        $this->assertSame(1, ThreadReport::query()->where('thread_reply_id', $reply->id)->count());
        $this->assertStringStartsWith('app:', ThreadReport::query()->first()->reporter_token);

        $this->postJson("/api/v1/threads/{$thread->id}/report", ['reason' => 'boring'], $headers)->assertUnprocessable();
    }

    public function test_muting_a_reply_author_hides_their_replies_from_that_phone_only(): void
    {
        $thread = $this->thread();
        $loud = $this->reply($thread, 'loud-author', 'Hot take');
        $this->reply($thread, 'calm-author', 'Fair point');
        $headers = $this->phoneHeaders();

        $this->postJson("/api/v1/thread-replies/{$loud->id}/mute-author", [], $headers)
            ->assertOk()
            ->assertJsonPath('data.muted', true);

        $bodies = collect($this->getJson("/api/v1/threads/{$thread->id}", $headers)->json('data.replies'))->pluck('body')->all();
        $this->assertSame(['Fair point'], $bodies);

        // Another phone still sees both.
        $this->assertCount(2, $this->getJson("/api/v1/threads/{$thread->id}", $this->phoneHeaders())->json('data.replies'));
    }

    public function test_you_cannot_mute_yourself(): void
    {
        [$device, $headers] = $this->phone();
        $thread = $this->thread();
        $mine = $this->reply($thread, $device->visitorToken());

        $this->postJson("/api/v1/thread-replies/{$mine->id}/mute-author", [], $headers)
            ->assertOk()
            ->assertJsonPath('data.muted', false);

        $this->assertSame(0, AuthorMute::query()->count());
    }

    public function test_hidden_threads_and_replies_cannot_be_reported(): void
    {
        $hidden = $this->thread();
        $hidden->forceFill(['status' => 'hidden'])->save();
        $reply = $this->reply($this->thread(), 'x');
        $reply->forceFill(['status' => 'hidden'])->save();
        $headers = $this->phoneHeaders();

        $this->postJson("/api/v1/threads/{$hidden->id}/report", ['reason' => 'spam'], $headers)->assertNotFound();
        $this->postJson("/api/v1/thread-replies/{$reply->id}/report", ['reason' => 'spam'], $headers)->assertNotFound();
        $this->postJson("/api/v1/thread-replies/{$reply->id}/mute-author", [], $headers)->assertNotFound();
    }

    // --- Chat --------------------------------------------------------------------

    public function test_chat_messages_say_which_are_yours_and_never_carry_the_author_token(): void
    {
        [$device, $headers] = $this->phone();

        $this->postJson('/api/v1/chat/messages', ['content' => 'hello room'], $headers)
            ->assertCreated()
            ->assertJsonPath('data.item.is_yours', true);
        $this->message('someone-else', 'hi');

        $items = $this->getJson('/api/v1/chat/messages', $headers)->assertOk()->json('data.items');

        $this->assertSame([true, false], array_column($items, 'is_yours'));
        $this->assertArrayNotHasKey('author_token', $items[0]);
        $this->assertSame($device->visitorToken(), ChatMessage::query()->where('content', 'hello room')->value('author_token'));
    }

    public function test_the_website_records_the_author_but_never_sends_it_out(): void
    {
        $this->postJson('/chat/messages', ['content' => 'from a browser'])->assertOk();
        $this->message('someone-else', 'second');

        $this->assertNotNull(ChatMessage::query()->where('content', 'from a browser')->value('author_token'));
        $fetched = $this->getJson('/chat/messages')->assertOk()->json('items');
        $this->assertArrayNotHasKey('author_token', $fetched[0]);
        $this->assertArrayNotHasKey('ip_hash', $fetched[0]);
    }

    public function test_a_phone_reports_a_chat_message_once(): void
    {
        $message = $this->message('someone-else', 'buy followers here');
        $headers = $this->phoneHeaders();

        $this->postJson("/api/v1/chat/messages/{$message->id}/report", ['reason' => 'spam'], $headers)
            ->assertOk()
            ->assertJsonPath('data.reported', true);
        $this->postJson("/api/v1/chat/messages/{$message->id}/report", ['reason' => 'spam'], $headers)->assertOk();

        $this->assertSame(1, ChatMessageReport::query()->count());
        $this->postJson("/api/v1/chat/messages/{$message->id}/report", ['reason' => 'nope'], $headers)->assertUnprocessable();
    }

    public function test_muting_a_chat_author_hides_them_from_that_phone_in_history_and_polls(): void
    {
        $loud = $this->message('loud-author', 'first');
        $this->message('calm-author', 'second');
        $old = $this->message(null, 'from before authors were recorded');
        $headers = $this->phoneHeaders();

        $this->postJson("/api/v1/chat/messages/{$loud->id}/mute-author", [], $headers)
            ->assertOk()
            ->assertJsonPath('data.muted', true);
        $this->message('loud-author', 'third');

        $history = array_column($this->getJson('/api/v1/chat/messages', $headers)->json('data.items'), 'content');
        $this->assertSame(['second', 'from before authors were recorded'], $history);

        $poll = array_column($this->getJson("/api/v1/chat/messages?after={$old->id}", $headers)->json('data.items'), 'content');
        $this->assertSame([], $poll);

        // Everyone else, including the website, still sees all four.
        $this->assertCount(4, $this->getJson('/api/v1/chat/messages', $this->phoneHeaders())->json('data.items'));
        $this->assertCount(4, $this->getJson('/chat/messages')->json('items'));

        // A message with no recorded author can't be muted.
        $this->postJson("/api/v1/chat/messages/{$old->id}/mute-author", [], $headers)->assertJsonPath('data.muted', false);
    }

    public function test_a_hidden_message_leaves_the_room_for_everyone(): void
    {
        $bad = $this->message('someone', 'something awful');
        $this->message('someone', 'fine');
        $bad->forceFill(['status' => 'hidden'])->save();

        $this->assertSame(['fine'], array_column($this->getJson('/api/v1/chat/messages', $this->phoneHeaders())->json('data.items'), 'content'));
        $this->assertSame(['fine'], array_column($this->getJson('/chat/messages')->json('items'), 'content'));
        $this->postJson("/api/v1/chat/messages/{$bad->id}/report", ['reason' => 'hate'], $this->phoneHeaders())->assertNotFound();
    }

    // --- The moderators' chat queue ----------------------------------------------

    public function test_admins_see_chat_reports_and_hiding_closes_them(): void
    {
        $message = $this->message('someone', 'reported line');
        $headers = $this->phoneHeaders();
        $this->postJson("/api/v1/chat/messages/{$message->id}/report", ['reason' => 'harassment'], $headers);
        $this->postJson("/api/v1/chat/messages/{$message->id}/report", ['reason' => 'hate'], $this->phoneHeaders());
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->getJson('/admin/chat-reports')
            ->assertOk()
            ->assertJsonPath('openCount', 2)
            ->assertJsonPath('items.0.message.content', 'reported line')
            ->assertJsonMissingPath('items.0.message.author_token');

        $this->actingAs($admin)->postJson("/admin/chat-messages/{$message->id}/hide")->assertOk();

        $this->assertSame('hidden', $message->refresh()->status);
        $this->assertSame(0, ChatMessageReport::query()->open()->count());

        $this->actingAs($admin)->postJson("/admin/chat-messages/{$message->id}/restore")->assertOk();
        $this->assertSame('visible', $message->refresh()->status);
    }

    public function test_dismissing_a_report_leaves_the_message_up(): void
    {
        $message = $this->message('someone', 'harmless');
        $this->postJson("/api/v1/chat/messages/{$message->id}/report", ['reason' => 'other'], $this->phoneHeaders());
        $report = ChatMessageReport::query()->sole();

        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->postJson("/admin/chat-reports/{$report->id}/resolve")
            ->assertOk();

        $this->assertSame('resolved', $report->refresh()->status);
        $this->assertSame('visible', $message->refresh()->status);
    }

    public function test_students_cannot_reach_the_chat_queue(): void
    {
        $message = $this->message('someone', 'x');

        $this->actingAs(User::factory()->create())->getJson('/admin/chat-reports')->assertForbidden();
        $this->actingAs(User::factory()->create())->postJson("/admin/chat-messages/{$message->id}/hide")->assertForbidden();
    }

    // --- Fixtures ----------------------------------------------------------------

    private function thread(): Thread
    {
        return Thread::create([
            'title' => 'A thread',
            'body' => 'Body',
            'topic' => 'campus',
            'author_token' => 'thread-author',
            'ip_hash' => 'h',
            'last_activity_at' => now(),
        ]);
    }

    private function reply(Thread $thread, string $authorToken, string $body = 'A reply'): ThreadReply
    {
        $reply = new ThreadReply([
            'thread_id' => $thread->id,
            'parent_id' => null,
            'depth' => 0,
            'body' => $body,
            'author_token' => $authorToken,
            'ip_hash' => 'h',
        ]);
        $reply->created_at = now();
        $reply->save();

        return $reply;
    }

    private function message(?string $authorToken, string $content): ChatMessage
    {
        $message = new ChatMessage(['nickname' => 'Someone42', 'content' => $content, 'ip_hash' => 'h', 'author_token' => $authorToken]);
        $message->sent_at = now();
        $message->save();

        return $message->refresh();
    }
}
