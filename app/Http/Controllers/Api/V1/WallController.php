<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\AuthorMute;
use App\Models\Submission;
use App\Services\Wall\WallFeed;
use App\Services\WallVisitor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The wall, for the app: pages of approved posts, the summary, and one post with its comments. */
class WallController extends ApiController
{
    public function __construct(private readonly WallFeed $feed) {}

    public function index(Request $request): JsonResponse
    {
        $sort = in_array($request->query('sort'), WallFeed::SORTS, true) ? $request->query('sort') : 'new';
        $hashtag = $request->query('hashtag');

        $page = $this->feed->page(
            $sort,
            is_string($hashtag) ? $hashtag : null,
            max(0, (int) $request->query('cursor', 0)),
            WallVisitor::token($request),
        );

        return $this->data($page['posts'], meta: ['next_cursor' => $page['next_cursor']]);
    }

    public function summary(Request $request): JsonResponse
    {
        return $this->data($this->feed->summary(WallVisitor::token($request)));
    }

    public function show(Request $request, Submission $submission): JsonResponse
    {
        abort_unless($submission->status === 'approved', 404);

        $token = WallVisitor::token($request);

        return $this->data([
            'post' => $this->feed->post($submission, $token),
            'comments' => $this->feed->commentTree($submission, $token, AuthorMute::tokensMutedBy($token)),
            'more_posts' => $this->feed->present($this->feed->morePosts($submission), $token),
        ]);
    }
}
