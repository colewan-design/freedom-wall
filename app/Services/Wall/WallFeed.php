<?php

namespace App\Services\Wall;

use App\Models\Submission;
use App\Models\SubmissionComment;
use App\Models\SubmissionCommentVote;
use App\Models\SubmissionVote;
use App\Rules\MediaAttachment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/**
 * What the wall reads: approved posts with their scores, a post's comment
 * tree, and the "more from the wall" list. Shared by the website and the app,
 * so both count votes and comments the same way.
 */
class WallFeed
{
    public const PAGE_SIZE = 20;

    public const SORTS = ['new', 'top', 'discussed'];

    public const MORE_POSTS_LIMIT = 5;

    /** The web's featured post is one of the twenty newest. */
    private const FEATURED_POOL = 20;

    /** The board's day starts at Manila midnight, not UTC midnight. */
    private const BOARD_TIMEZONE = 'Asia/Manila';

    /**
     * Approved posts with their net score, both vote counts and the number of
     * comments anyone can see.
     *
     * select() before withSum(): passing columns to get() instead would be
     * ignored once the aggregate has put a select on the query, and the rows
     * would come back holding nothing but the score.
     */
    public static function query(): Builder
    {
        return Submission::query()
            ->approved()
            ->select(['id', 'content', 'image_url', 'images', 'reviewed_at'])
            ->withSum('votes as score', 'value')
            ->withCount([
                'votes as upvotes' => fn ($votes) => $votes->where('value', 1),
                'votes as downvotes' => fn ($votes) => $votes->where('value', -1),
                'comments as comment_count' => fn ($comments) => $comments->visible(),
            ]);
    }

    /**
     * One page of the wall. The cursor is an offset: the app only ever asks
     * for the page after the one it has, and it drops repeats by id when a new
     * post shifts the list under it.
     *
     * @return array{posts: list<array<string, mixed>>, next_cursor: ?string}
     */
    public function page(string $sort, ?string $hashtag, int $offset, string $token, int $limit = self::PAGE_SIZE): array
    {
        $query = self::query();

        if (filled($hashtag)) {
            $this->whereTagged($query, $hashtag);
        }

        match ($sort) {
            'top' => $query->orderByDesc('score')->orderByDesc('reviewed_at'),
            'discussed' => $query->orderByDesc('comment_count')->orderByDesc('reviewed_at'),
            default => $query->orderByDesc('reviewed_at'),
        };

        $rows = $query->orderByDesc('id')->offset(max(0, $offset))->limit($limit + 1)->get();
        $hasMore = $rows->count() > $limit;

        return [
            'posts' => $this->present($rows->take($limit), $token),
            'next_cursor' => $hasMore ? (string) (max(0, $offset) + $limit) : null,
        ];
    }

    /**
     * The top of the wall: the post count, today's count, and the featured
     * post. The web picks the featured post from the twenty newest with a
     * date seed, so it holds still all day and changes at Manila midnight.
     *
     * @return array{total_posts: int, posts_today: int, featured: ?array<string, mixed>}
     */
    public function summary(string $token): array
    {
        $startOfDay = now(self::BOARD_TIMEZONE)->startOfDay()->utc();
        $pool = self::query()->orderByDesc('reviewed_at')->orderByDesc('id')->limit(self::FEATURED_POOL)->get();
        $featured = null;

        if ($pool->isNotEmpty()) {
            $seed = (int) now(self::BOARD_TIMEZONE)->format('Ymd');
            $featured = $this->present(new EloquentCollection([$pool[$seed % $pool->count()]]), $token)[0];
        }

        return [
            'total_posts' => Submission::query()->approved()->count(),
            'posts_today' => Submission::query()->approved()->where('reviewed_at', '>=', $startOfDay)->count(),
            'featured' => $featured,
        ];
    }

    /** @return array<string, mixed> one approved post, as the app shows it */
    public function post(Submission $submission, string $token): array
    {
        $post = self::query()->whereKey($submission->id)->firstOrFail();

        return $this->present(new EloquentCollection([$post]), $token)[0];
    }

    /**
     * The rail's "More from the wall": the newest few approved posts other
     * than this one, so a reader who finishes here has somewhere to go.
     *
     * @return EloquentCollection<int, Submission>
     */
    public function morePosts(Submission $submission, int $limit = self::MORE_POSTS_LIMIT): EloquentCollection
    {
        return self::query()
            ->whereKeyNot($submission->id)
            ->orderByDesc('reviewed_at')
            ->limit($limit)
            ->get();
    }

    /**
     * Posts as the app reads them, with this visitor's own vote on each.
     *
     * @param  Collection<int, Submission>  $posts
     * @return list<array<string, mixed>>
     */
    public function present(Collection $posts, string $token): array
    {
        $yourVotes = $posts->isEmpty()
            ? collect()
            : SubmissionVote::query()
                ->where('voter_token', $token)
                ->whereIn('submission_id', $posts->pluck('id'))
                ->pluck('value', 'submission_id');

        return $posts
            ->map(fn (Submission $post) => self::payload($post, (int) ($yourVotes[$post->id] ?? 0)))
            ->values()
            ->all();
    }

    /** @return array<string, mixed> */
    public static function payload(Submission $post, int $yourVote = 0): array
    {
        return [
            'id' => $post->id,
            'content' => $post->content,
            // The app is told what each file is rather than guessing from the
            // extension the way the web page does.
            'media' => array_map(
                fn (string $url) => ['url' => $url, 'type' => self::mediaType($url)],
                $post->image_urls,
            ),
            'reviewed_at' => $post->reviewed_at,
            'score' => (int) ($post->score ?? 0),
            'upvotes' => (int) ($post->upvotes ?? 0),
            'downvotes' => (int) ($post->downvotes ?? 0),
            'comment_count' => (int) ($post->comment_count ?? 0),
            'your_vote' => $yourVote,
        ];
    }

    /** Stored files are named by their detected type (MediaAttachment::extensionFor). */
    public static function mediaType(string $url): string
    {
        $extension = strtolower(pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION));

        return in_array($extension, MediaAttachment::VIDEO_TYPES, true) ? 'video' : 'image';
    }

    /**
     * The whole conversation, nested. A post's comments load in one query and
     * are assembled in memory — the indent cap keeps the recursion shallow.
     *
     * Taken-down comments are loaded with the rest rather than filtered out in
     * SQL: dropping one would orphan every reply beneath it. A hidden comment
     * with replies under it stays as a "[removed]" marker, its text left out,
     * and so does one by an author this reader muted. A held one is shown only
     * to the visitor who wrote it.
     *
     * @param  list<string>  $mutedTokens
     * @return list<array<string, mixed>>
     */
    public function commentTree(Submission $submission, string $token, array $mutedTokens = []): array
    {
        $rows = $submission->comments()
            ->withSum('votes as score', 'value')
            ->orderBy('id')
            ->get();

        if ($rows->isEmpty()) {
            return [];
        }

        $myVotes = SubmissionCommentVote::query()
            ->where('voter_token', $token)
            ->whereIn('submission_comment_id', $rows->pluck('id'))
            ->pluck('value', 'submission_comment_id');

        // Grouped on 0 rather than null: Collection::groupBy turns a null key
        // into '', which is a sharp edge worth stepping around.
        $byParent = $rows->groupBy(fn (SubmissionComment $comment) => $comment->parent_id ?? 0);

        $build = function (int $parentId) use (&$build, $byParent, $myVotes, $token, $mutedTokens): array {
            $nodes = [];

            foreach ($byParent->get($parentId, new Collection) as $comment) {
                $children = $build($comment->id);
                $yours = $comment->author_token === $token;
                $held = $comment->status === 'held' && $yours;
                $muted = in_array($comment->author_token, $mutedTokens, true);
                $removed = (! $comment->isVisible() && ! $held) || $muted;

                // A marker earns its place only while something still hangs
                // off it; a removed comment with nothing underneath goes.
                if ($removed && $children === []) {
                    continue;
                }

                $nodes[] = [
                    'id' => $comment->id,
                    'parent_id' => $comment->parent_id,
                    'depth' => $comment->depth,
                    'removed' => $removed,
                    'held' => $held,
                    'body' => $removed ? null : $comment->body,
                    'created_at' => $comment->created_at,
                    'score' => $removed ? 0 : (int) ($comment->score ?? 0),
                    'your_vote' => $removed ? 0 : (int) ($myVotes[$comment->id] ?? 0),
                    'is_yours' => ! $removed && $yours,
                    'children' => $children,
                ];
            }

            return $nodes;
        };

        return $build(0);
    }

    /**
     * Posts filed under a hashtag. The tag lives at the end of the post body
     * rather than in a column (see WallWriter::withCategoryHashtag). The
     * escape character is spelled out because SQLite has no default one.
     */
    private function whereTagged(Builder $query, string $hashtag): void
    {
        $tag = mb_strtolower(ltrim(trim($hashtag), '#'));

        if (preg_match('/^[\p{L}\p{N}_-]{1,32}$/u', $tag) !== 1) {
            $query->whereRaw('1 = 0');

            return;
        }

        $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $tag);

        $query->whereRaw("content LIKE ? ESCAPE '!'", ['%#'.$escaped]);
    }
}
