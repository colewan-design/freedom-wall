<?php

namespace App\Jobs;

use App\Models\Submission;
use App\Services\Push\WallPush;
use Illuminate\Foundation\Bus\Dispatchable;

/**
 * "Your post is live" for posts a moderator just approved. Dispatched after
 * the response, so approving never waits on Google; with no queue worker on
 * the server that's the cheapest way off the request. A push lost here isn't
 * lost for good: the app checks its receipts every 15 minutes regardless.
 */
class SendPostLivePushes
{
    use Dispatchable;

    /** @param  list<int>  $submissionIds */
    public function __construct(public readonly array $submissionIds) {}

    public function handle(WallPush $push): void
    {
        if ($this->submissionIds === [] || ! $push->enabled()) {
            return;
        }

        // Read again: only what is still approved by now gets announced.
        $push->postsWentLive(
            Submission::query()
                ->approved()
                ->whereIn('id', $this->submissionIds)
                ->whereNotNull('receipt_hash')
                ->get(['id', 'status', 'receipt_hash'])
        );
    }
}
