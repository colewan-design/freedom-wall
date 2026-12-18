<?php

namespace App\Jobs;

use App\Models\MobileDevice;
use App\Models\Submission;
use App\Services\ContentRisk;
use App\Services\Push\FcmClient;
use Illuminate\Foundation\Bus\Dispatchable;

/**
 * "A post needs review now", to every paired moderator phone, at any hour,
 * for a submission the risk check flags as self-harm or scores in the high
 * band. Sent after the response, so posting never waits on Google.
 *
 * The push carries the submission's id and why it was flagged, never its
 * text: a lock screen is easy to read over a shoulder.
 */
class SendModeratorAlerts
{
    use Dispatchable;

    /** A moderator who was offline for longer reads the queue anyway. */
    private const TTL_SECONDS = 6 * 3600;

    public function __construct(public readonly int $submissionId) {}

    /** Whether [risk] is worth waking a moderator for. */
    public static function warranted(ContentRisk $risk): bool
    {
        return $risk->has('self_harm') || $risk->level() === 'high';
    }

    public function handle(FcmClient $fcm): void
    {
        $submission = Submission::query()->find($this->submissionId);
        if ($submission === null || $submission->status !== 'pending' || ! $fcm->enabled()) {
            return;
        }

        $risk = new ContentRisk((int) $submission->risk_score, (array) $submission->risk_flags);
        $data = [
            'type' => 'moderation_alert',
            'submission_id' => $submission->id,
            'reason' => $risk->has('self_harm') ? 'self_harm' : 'high_risk',
        ];

        MobileDevice::query()
            ->whereNotNull('moderator_user_id')
            ->whereNotNull('push_token')
            ->with('moderator')
            ->get()
            ->filter(fn (MobileDevice $device) => $device->isModerator())
            ->each(function (MobileDevice $device) use ($fcm, $data) {
                $result = $fcm->sendToToken((string) $device->push_token, $data, [
                    'priority' => 'high',
                    'ttl' => self::TTL_SECONDS,
                ]);

                if ($result === FcmClient::INVALID_TOKEN) {
                    $device->forceFill(['push_token' => null])->save();
                }
            });
    }
}
