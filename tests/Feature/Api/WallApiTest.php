<?php

namespace Tests\Feature\Api;

use App\Models\Submission;
use App\Models\SubmissionComment;
use App\Models\SubmissionReport;
use App\Models\SubmissionVote;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WallApiTest extends TestCase
{
    use RefreshDatabase;
    use UsesApiDevice;

    public function test_the_feed_pages_with_a_cursor_and_filters_by_hashtag(): void
    {
        foreach (range(1, 25) as $i) {
            $this->approvedPost([
                'content' => "Post {$i} #".($i % 5 === 0 ? 'kilig' : 'rant'),
                'reviewed_at' => now()->subMinutes(100 - $i),
            ]);
        }
        $this->approvedPost(['content' => 'Not yet #rant', 'status' => 'pending']);

        $headers = $this->phoneHeaders();

        $first = $this->getJson('/api/v1/wall', $headers)
            ->assertOk()
            ->assertJsonCount(20, 'data')
            ->assertJsonPath('data.0.content', 'Post 25 #kilig')
            ->assertJsonPath('meta.next_cursor', '20');

        $this->getJson('/api/v1/wall?cursor='.$first->json('meta.next_cursor'), $headers)
            ->assertJsonCount(5, 'data')
            ->assertJsonPath('meta.next_cursor', null);

        $this->getJson('/api/v1/wall?hashtag=kilig', $headers)
            ->assertJsonCount(5, 'data')
            ->assertJsonPath('data.0.content', 'Post 25 #kilig');
    }

    public function test_top_sorts_by_score_and_media_says_what_each_file_is(): void
    {
        $quiet = $this->approvedPost(['content' => 'Quiet #rant']);
        $loved = $this->approvedPost([
            'content' => 'Loved #kilig',
            'reviewed_at' => now()->subDay(),
            'images' => ['https://freedom-wall.test/media/uploads/a.jpg', 'https://freedom-wall.test/media/uploads/b.mp4'],
        ]);
        SubmissionVote::create(['submission_id' => $loved->id, 'voter_token' => 'x', 'value' => 1]);

        $this->getJson('/api/v1/wall?sort=top', $this->phoneHeaders())
            ->assertJsonPath('data.0.id', $loved->id)
            ->assertJsonPath('data.0.score', 1)
            ->assertJsonPath('data.0.upvotes', 1)
            ->assertJsonPath('data.0.media.0.type', 'image')
            ->assertJsonPath('data.0.media.1.type', 'video')
            ->assertJsonPath('data.1.id', $quiet->id);
    }

    public function test_the_summary_counts_the_wall_and_features_a_post(): void
    {
        $this->approvedPost();
        $this->approvedPost(['content' => 'Old #rant', 'reviewed_at' => now()->subDays(3)]);

        $this->getJson('/api/v1/wall/summary', $this->phoneHeaders())
            ->assertOk()
            ->assertJsonPath('data.total_posts', 2)
            ->assertJsonStructure(['data' => ['posts_today', 'featured' => ['id', 'content', 'media']]]);
    }

    public function test_votes_toggle_per_phone_and_report_all_three_counts(): void
    {
        $post = $this->approvedPost();
        $headers = $this->phoneHeaders();

        $this->postJson("/api/v1/submissions/{$post->id}/vote", ['value' => 1], $headers)
            ->assertExactJson(['data' => ['score' => 1, 'upvotes' => 1, 'downvotes' => 0, 'your_vote' => 1]]);

        $this->postJson("/api/v1/submissions/{$post->id}/vote", ['value' => -1], $headers)
            ->assertExactJson(['data' => ['score' => -1, 'upvotes' => 0, 'downvotes' => 1, 'your_vote' => -1]]);

        $this->postJson("/api/v1/submissions/{$post->id}/vote", ['value' => -1], $headers)
            ->assertExactJson(['data' => ['score' => 0, 'upvotes' => 0, 'downvotes' => 0, 'your_vote' => 0]]);

        $this->getJson("/api/v1/wall/{$post->id}", $headers)->assertJsonPath('data.post.your_vote', 0);
    }

    public function test_a_phone_comments_and_another_phone_mutes_that_author(): void
    {
        $post = $this->approvedPost();
        $author = $this->phoneHeaders();
        $reader = $this->phoneHeaders();

        $comment = $this->postJson("/api/v1/wall/{$post->id}/comments", ['body' => ' Same here. '], $author)
            ->assertCreated()
            ->assertJsonPath('data.item.body', 'Same here.')
            ->assertJsonPath('data.item.is_yours', true)
            ->assertJsonPath('data.comment_count', 1)
            ->assertJsonPath('data.held', false)
            ->json('data.item');

        $this->getJson("/api/v1/wall/{$post->id}", $reader)
            ->assertJsonPath('data.comments.0.body', 'Same here.')
            ->assertJsonPath('data.comments.0.is_yours', false);

        $this->postJson("/api/v1/wall-comments/{$comment['id']}/mute-author", [], $reader)
            ->assertOk()
            ->assertJsonPath('data.muted', true);

        $this->getJson("/api/v1/wall/{$post->id}", $reader)->assertJsonCount(0, 'data.comments');

        // The author still sees their own comment, and cannot mute themselves.
        $this->getJson("/api/v1/wall/{$post->id}", $author)->assertJsonCount(1, 'data.comments');
        $this->postJson("/api/v1/wall-comments/{$comment['id']}/mute-author", [], $author)
            ->assertJsonPath('data.muted', false);
    }

    public function test_comments_and_posts_can_be_reported_once_per_phone(): void
    {
        $post = $this->approvedPost();
        $headers = $this->phoneHeaders();
        $comment = SubmissionComment::create([
            'submission_id' => $post->id, 'depth' => 0, 'body' => 'Mean', 'status' => 'visible',
            'author_token' => 'someone', 'ip_hash' => 'h',
        ]);

        $this->postJson("/api/v1/wall-comments/{$comment->id}/report", ['reason' => 'harassment'], $headers)->assertOk();
        $this->postJson("/api/v1/wall-comments/{$comment->id}/report", ['reason' => 'harassment'], $headers)->assertOk();
        $this->assertSame(1, $comment->reports()->count());

        $this->postJson("/api/v1/submissions/{$post->id}/report", ['reason' => 'personal-info'], $headers)->assertOk();
        $this->postJson("/api/v1/submissions/{$post->id}/report", ['reason' => 'personal-info'], $headers)->assertOk();
        $this->assertSame(1, SubmissionReport::query()->count());

        $this->postJson("/api/v1/submissions/{$post->id}/report", ['reason' => 'made-up'], $headers)
            ->assertUnprocessable();
    }

    public function test_a_post_from_the_app_is_queued_with_its_hashtag_and_tracked_by_receipt(): void
    {
        $headers = $this->phoneHeaders();

        $receipt = $this->post('/api/v1/submissions', ['content' => 'Thesis week again', 'category' => '#Rant'], [
            ...$headers,
            'Accept' => 'application/json',
        ])
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.support', null)
            ->json('data.receipt');

        $submission = Submission::query()->sole();
        $this->assertSame("Thesis week again\n\n#rant", $submission->content);
        $this->assertSame('pending', $submission->status);
        $this->assertSame(hash('sha256', $receipt), $submission->receipt_hash);

        $this->getJson('/api/v1/submissions/receipts?r[]='.$receipt.'&r[]=unknown', $headers)
            ->assertExactJson(['data' => [['receipt' => $receipt, 'status' => 'pending', 'post_id' => null]]]);

        $submission->forceFill(['status' => 'approved', 'reviewed_at' => now()])->save();

        $this->getJson('/api/v1/submissions/receipts?r[]='.$receipt, $headers)
            ->assertJsonPath('data.0.status', 'approved')
            ->assertJsonPath('data.0.post_id', $submission->id);
    }

    public function test_a_blocked_post_is_refused_without_a_captcha(): void
    {
        config(['services.turnstile.secret' => 'secret']);

        $this->postJson('/api/v1/submissions', ['content' => 'gago kayong lahat', 'category' => 'rant'], $this->phoneHeaders())
            ->assertUnprocessable()
            ->assertJsonValidationErrors('content');

        // A clean one goes through: the phone already passed Turnstile once.
        $this->postJson('/api/v1/submissions', ['content' => 'Anyone up for a study session?', 'category' => 'question'], $this->phoneHeaders())
            ->assertCreated();

        $this->assertSame(1, Submission::query()->count());
    }

    public function test_a_retried_post_with_the_same_idempotency_key_is_stored_once(): void
    {
        $headers = [...$this->phoneHeaders(), 'Idempotency-Key' => 'draft-123'];

        $first = $this->postJson('/api/v1/submissions', ['content' => 'Once only', 'category' => 'rant'], $headers)
            ->assertCreated();

        $this->postJson('/api/v1/submissions', ['content' => 'Once only', 'category' => 'rant'], $headers)
            ->assertCreated()
            ->assertHeader('Idempotent-Replayed', 'true')
            ->assertJsonPath('data.receipt', $first->json('data.receipt'));

        $this->assertSame(1, Submission::query()->count());
    }

    public function test_a_moderator_can_take_down_a_reported_post(): void
    {
        $post = $this->approvedPost();
        $this->postJson("/api/v1/submissions/{$post->id}/report", ['reason' => 'personal-info'], $this->phoneHeaders())->assertOk();

        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->getJson('/admin/wall-post-reports')
            ->assertOk()
            ->assertJsonPath('openCount', 1)
            ->assertJsonPath('items.0.post.id', $post->id);

        $this->actingAs($admin)->postJson("/admin/wall-posts/{$post->id}/take-down")
            ->assertOk()
            ->assertJsonPath('status', 'rejected');

        $this->assertSame('privacy', $post->refresh()->rejection_reason);
        $this->assertSame(0, SubmissionReport::query()->open()->count());
        $this->getJson("/api/v1/wall/{$post->id}", $this->phoneHeaders())->assertNotFound();
    }

    public function test_a_phone_and_a_browser_are_separate_voters_on_the_same_post(): void
    {
        $post = $this->approvedPost();

        $this->postJson(route('submissions.vote', $post), ['value' => 1])->assertOk();
        $this->postJson("/api/v1/submissions/{$post->id}/vote", ['value' => 1], $this->phoneHeaders())
            ->assertJsonPath('data.score', 2);

        $this->assertSame(1, SubmissionVote::query()->where('voter_token', 'like', 'app:%')->count());
    }
}
