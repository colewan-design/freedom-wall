<?php

namespace Tests\Feature;

use App\Models\Submission;
use App\Models\SubmissionComment;
use App\Models\SubmissionCommentReport;
use App\Models\SubmissionCommentVote;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class WallCommentTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_approved_post_has_its_own_page(): void
    {
        $post = $this->approved(['content' => 'Library aircon is broken again. #rant']);

        $this->get(route('wall.show', $post))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('WallPost')
                ->where('post.id', $post->id)
                ->where('post.comment_count', 0)
                ->where('post.your_vote', 0)
                ->has('comments', 0)
                ->has('reportReasons'));
    }

    public function test_a_post_that_is_not_approved_has_no_page_and_takes_no_comments(): void
    {
        $pending = $this->approved(['status' => 'pending', 'reviewed_at' => null]);

        $this->get(route('wall.show', $pending))->assertNotFound();

        $this->postJson(route('wall.comments.store', $pending), ['body' => 'Hello'])
            ->assertNotFound();

        $this->assertSame(0, SubmissionComment::query()->count());
    }

    public function test_a_visitor_can_comment_and_the_comment_goes_live(): void
    {
        $post = $this->approved();

        $response = $this->postJson(route('wall.comments.store', $post), ['body' => '  Same here, sobrang init.  '])
            ->assertOk()
            ->assertJson([
                'held' => false,
                'commentCount' => 1,
                'item' => [
                    'body' => 'Same here, sobrang init.',
                    'depth' => 0,
                    'parent_id' => null,
                    'is_yours' => true,
                ],
            ]);

        $comment = SubmissionComment::query()->sole();
        $this->assertSame('visible', $comment->status);

        // The new comment renders straight from this response, so it has to
        // carry a real timestamp — not null, which the page reads as 1970.
        $this->assertNotNull($response->json('item.created_at'));

        // A second browser sees it too, without the "you" mark.
        $this->flushSession();

        $this->get(route('wall.show', $post))
            ->assertInertia(fn (Assert $page) => $page
                ->has('comments', 1)
                ->where('comments.0.body', 'Same here, sobrang init.')
                ->where('comments.0.is_yours', false)
                ->where('post.comment_count', 1));
    }

    public function test_a_blank_or_blocked_comment_is_refused(): void
    {
        $post = $this->approved();

        $this->postJson(route('wall.comments.store', $post), ['body' => '    '])
            ->assertStatus(422)
            ->assertJsonValidationErrors('body');

        $this->postJson(route('wall.comments.store', $post), ['body' => 'Tangina ng prof ko'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('body');

        $this->assertSame(0, SubmissionComment::query()->count());
    }

    public function test_replies_nest_and_stop_indenting_at_the_cap(): void
    {
        $post = $this->approved();

        $parentId = null;
        $ids = [];

        // One past the cap: the last reply should land beside its parent.
        foreach (range(0, SubmissionComment::MAX_DEPTH + 1) as $level) {
            $response = $this->postJson(route('wall.comments.store', $post), [
                'body' => "Level {$level}",
                'parent_id' => $parentId,
            ])->assertOk();

            $parentId = $response->json('item.id');
            $ids[] = $parentId;
        }

        $deepest = SubmissionComment::query()->find(end($ids));
        $capped = SubmissionComment::query()->find($ids[SubmissionComment::MAX_DEPTH]);

        $this->assertSame(SubmissionComment::MAX_DEPTH, $deepest->depth);
        $this->assertSame($capped->parent_id, $deepest->parent_id);

        $this->get(route('wall.show', $post))
            ->assertInertia(fn (Assert $page) => $page
                ->has('comments', 1)
                ->where('comments.0.children.0.body', 'Level 1'));
    }

    public function test_a_reply_to_a_comment_on_another_post_lands_at_the_top_level(): void
    {
        $post = $this->approved();
        $other = $this->approved();

        $foreign = $this->comment($other);

        $this->postJson(route('wall.comments.store', $post), [
            'body' => 'Wrong thread',
            'parent_id' => $foreign->id,
        ])->assertOk()->assertJsonPath('item.parent_id', null);
    }

    public function test_a_comment_with_contact_details_is_held_for_a_moderator(): void
    {
        $post = $this->approved();

        $this->postJson(route('wall.comments.store', $post), [
            'body' => 'Text mo siya 09171234567',
        ])->assertOk()->assertJson(['held' => true, 'commentCount' => 0, 'item' => ['held' => true]]);

        $comment = SubmissionComment::query()->sole();
        $this->assertSame('held', $comment->status);

        $report = SubmissionCommentReport::query()->sole();
        $this->assertSame(SubmissionCommentReport::AUTO_HELD, $report->reason);
        $this->assertSame($comment->id, $report->submission_comment_id);

        // The author still sees it, marked as waiting.
        $this->get(route('wall.show', $post))
            ->assertInertia(fn (Assert $page) => $page
                ->has('comments', 1)
                ->where('comments.0.held', true));

        // Nobody else does.
        $this->flushSession();

        $this->get(route('wall.show', $post))
            ->assertInertia(fn (Assert $page) => $page->has('comments', 0));

        $this->get(route('wall'))
            ->assertInertia(fn (Assert $page) => $page->where('posts.0.comment_count', 0));
    }

    public function test_a_comment_that_reads_as_self_harm_is_held_and_answered_with_support(): void
    {
        $post = $this->approved();

        $this->postJson(route('wall.comments.store', $post), [
            'body' => 'Honestly I want to die after this sem',
        ])
            ->assertOk()
            ->assertJsonPath('held', true)
            ->assertJsonStructure(['support' => ['message', 'lines']]);
    }

    public function test_a_browser_holds_one_vote_per_comment(): void
    {
        $comment = $this->comment($this->approved());

        $this->postJson(route('wall.comments.vote', $comment), ['value' => 1])
            ->assertOk()->assertJson(['score' => 1, 'your_vote' => 1]);

        $this->postJson(route('wall.comments.vote', $comment), ['value' => -1])
            ->assertOk()->assertJson(['score' => -1, 'your_vote' => -1]);

        $this->postJson(route('wall.comments.vote', $comment), ['value' => -1])
            ->assertOk()->assertJson(['score' => 0, 'your_vote' => 0]);

        $this->assertSame(0, SubmissionCommentVote::query()->count());

        $this->postJson(route('wall.comments.vote', $comment), ['value' => 5])->assertStatus(422);
    }

    public function test_reporting_a_comment_twice_files_one_report(): void
    {
        $comment = $this->comment($this->approved());

        $this->postJson(route('wall.comments.report', $comment), ['reason' => 'spam'])
            ->assertOk()->assertJson(['reported' => true]);
        $this->postJson(route('wall.comments.report', $comment), ['reason' => 'hate'])
            ->assertOk();

        $this->assertSame(1, SubmissionCommentReport::query()->count());

        $this->postJson(route('wall.comments.report', $comment), ['reason' => 'auto-held'])
            ->assertStatus(422);
    }

    public function test_a_hidden_comment_cannot_be_voted_on_or_reported(): void
    {
        $comment = $this->comment($this->approved(), ['status' => 'hidden']);

        $this->postJson(route('wall.comments.vote', $comment), ['value' => 1])->assertNotFound();
        $this->postJson(route('wall.comments.report', $comment), ['reason' => 'spam'])->assertNotFound();
    }

    public function test_a_hidden_comment_stays_as_a_marker_only_while_it_has_replies(): void
    {
        $post = $this->approved();

        $withReplies = $this->comment($post, ['body' => 'Taken down, but answered']);
        $this->comment($post, ['parent_id' => $withReplies->id, 'depth' => 1, 'body' => 'An answer']);
        $alone = $this->comment($post, ['body' => 'Taken down, nobody answered']);

        $withReplies->forceFill(['status' => 'hidden'])->save();
        $alone->forceFill(['status' => 'hidden'])->save();

        $this->get(route('wall.show', $post))
            ->assertInertia(fn (Assert $page) => $page
                ->has('comments', 1)
                ->where('comments.0.removed', true)
                ->where('comments.0.body', null)
                ->where('comments.0.children.0.body', 'An answer'));
    }

    public function test_the_wall_counts_only_visible_comments(): void
    {
        $post = $this->approved();

        $this->comment($post);
        $this->comment($post);
        $this->comment($post, ['status' => 'hidden']);
        $this->comment($post, ['status' => 'held']);

        $this->get(route('wall'))
            ->assertInertia(fn (Assert $page) => $page->where('posts.0.comment_count', 2));
    }

    public function test_a_moderator_can_hide_a_reported_comment_or_release_a_held_one(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $post = $this->approved();

        $reported = $this->comment($post);
        $this->postJson(route('wall.comments.report', $reported), ['reason' => 'harassment']);

        $this->postJson(route('wall.comments.store', $post), ['body' => 'Text mo siya 09171234567']);
        $held = SubmissionComment::query()->where('status', 'held')->sole();

        $this->actingAs($admin)
            ->getJson(route('admin.wall.comments.reports'))
            ->assertOk()
            ->assertJsonPath('openCount', 2)
            ->assertJsonCount(2, 'items');

        $this->actingAs($admin)->postJson(route('admin.wall.comments.hide', $reported))
            ->assertOk()->assertJson(['status' => 'hidden']);
        $this->actingAs($admin)->postJson(route('admin.wall.comments.restore', $held))
            ->assertOk()->assertJson(['status' => 'visible']);

        $this->assertSame('hidden', $reported->fresh()->status);
        $this->assertSame('visible', $held->fresh()->status);
        $this->assertSame(0, SubmissionCommentReport::query()->open()->count());
    }

    public function test_a_visitor_cannot_reach_the_moderation_endpoints(): void
    {
        $comment = $this->comment($this->approved());

        $this->postJson(route('admin.wall.comments.hide', $comment))->assertUnauthorized();
        $this->assertSame('visible', $comment->fresh()->status);
    }

    private function approved(array $attributes = []): Submission
    {
        $submission = new Submission;

        $submission->forceFill(array_merge([
            'content' => 'A post to talk about. #question',
            'status' => 'approved',
            'ip_hash' => 'test-hash',
            'submitted_at' => now(),
            'reviewed_at' => now()->subMinutes(Submission::query()->count() + 1),
        ], $attributes))->save();

        return $submission;
    }

    private function comment(Submission $post, array $attributes = []): SubmissionComment
    {
        return SubmissionComment::create(array_merge([
            'submission_id' => $post->id,
            'parent_id' => null,
            'depth' => 0,
            'body' => 'A comment.',
            'status' => 'visible',
            'author_token' => 'someone-else',
            'ip_hash' => 'test-hash',
        ], $attributes));
    }
}
