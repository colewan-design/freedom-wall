<?php

namespace Tests\Feature\Api;

use App\Models\Thread;
use App\Models\ThreadReply;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ThreadApiTest extends TestCase
{
    use RefreshDatabase;
    use UsesApiDevice;

    public function test_the_board_lists_threads_by_activity_and_filters_by_topic(): void
    {
        $this->thread(['title' => 'Quiet study spots?', 'topic' => 'study']);
        $this->thread(['title' => 'Jeep schedule after 7', 'topic' => 'campus']);
        $this->thread(['title' => 'Hidden one', 'topic' => 'study', 'status' => 'hidden']);

        $headers = $this->phoneHeaders();

        $this->getJson('/api/v1/threads', $headers)
            ->assertOk()
            ->assertJsonCount(2, 'data.items')
            ->assertJsonPath('data.topics.0', 'confession')
            ->assertJsonPath('data.stats.total_threads', 2);

        $this->getJson('/api/v1/threads?topic=%23Study', $headers)
            ->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.title', 'Quiet study spots?');
    }

    public function test_a_phone_starts_a_thread_replies_and_votes(): void
    {
        $headers = $this->phoneHeaders();

        $thread = $this->postJson('/api/v1/threads', [
            'title' => 'Best quiet study spots?',
            'body' => 'Where do you go when you need a socket?',
            'topic' => 'Study',
        ], $headers)
            ->assertCreated()
            ->assertJsonPath('data.topic', 'study')
            ->assertJsonPath('data.is_yours', true)
            ->assertJsonPath('data.reply_count', 0)
            ->json('data');

        $reply = $this->postJson("/api/v1/threads/{$thread['id']}/replies", ['body' => 'Reading room after 2 PM.'], $headers)
            ->assertCreated()
            ->assertJsonPath('data.reply_count', 1)
            ->assertJsonPath('data.item.is_yours', true)
            ->assertJsonPath('data.item.depth', 0)
            ->json('data.item');

        $this->assertNotNull($reply['created_at']);

        // A second phone votes; pressing the same arrow again takes it back.
        $other = $this->phoneHeaders();

        $this->postJson("/api/v1/thread-replies/{$reply['id']}/vote", ['value' => 1], $other)
            ->assertOk()
            ->assertExactJson(['data' => ['score' => 1, 'your_vote' => 1]]);

        $this->postJson("/api/v1/thread-replies/{$reply['id']}/vote", ['value' => 1], $other)
            ->assertExactJson(['data' => ['score' => 0, 'your_vote' => 0]]);

        // The other phone does not see the thread as its own.
        $this->getJson("/api/v1/threads/{$thread['id']}", $other)
            ->assertOk()
            ->assertJsonPath('data.is_yours', false)
            ->assertJsonPath('data.replies.0.is_yours', false);
    }

    public function test_a_view_counts_once_per_phone(): void
    {
        $thread = $this->thread();
        $headers = $this->phoneHeaders();

        $this->getJson("/api/v1/threads/{$thread->id}", $headers)->assertJsonPath('data.views_count', 1);
        $this->getJson("/api/v1/threads/{$thread->id}", $headers)->assertJsonPath('data.views_count', 1);
        $this->getJson("/api/v1/threads/{$thread->id}", $this->phoneHeaders())->assertJsonPath('data.views_count', 2);
    }

    public function test_hidden_threads_and_blocked_text_are_refused(): void
    {
        $headers = $this->phoneHeaders();
        $hidden = $this->thread(['status' => 'hidden']);

        $this->getJson("/api/v1/threads/{$hidden->id}", $headers)->assertNotFound();
        $this->postJson("/api/v1/threads/{$hidden->id}/replies", ['body' => 'hello'], $headers)->assertNotFound();

        $this->postJson('/api/v1/threads', ['title' => 'gago kayong lahat', 'body' => 'fine', 'topic' => 'rant'], $headers)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('title');

        $this->assertSame(0, ThreadReply::query()->count());
    }

    /** @param array<string, mixed> $attributes */
    private function thread(array $attributes = []): Thread
    {
        $thread = Thread::create([
            'title' => 'A thread',
            'body' => 'Body',
            'topic' => 'campus',
            'author_token' => 'someone',
            'ip_hash' => 'h',
            'last_activity_at' => now(),
        ]);

        if (isset($attributes['status'])) {
            $thread->forceFill(['status' => $attributes['status']])->save();
            unset($attributes['status']);
        }

        $thread->forceFill($attributes)->save();

        return $thread->refresh();
    }
}
