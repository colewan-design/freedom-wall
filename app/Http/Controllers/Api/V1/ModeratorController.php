<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Admin\SubmissionModerationController;
use App\Models\MobileDevice;
use App\Models\ModeratorPairingCode;
use App\Models\Submission;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Moderator mode in the app: pairing a phone with a dashboard code, its push
 * token for the urgent alerts, and the pending queue. Approve, reject and the
 * report queues reuse the dashboard's own controllers (see routes/api.php).
 */
class ModeratorController extends ApiController
{
    private const QUEUE_PAGE_SIZE = 20;

    /** Whether this phone is a moderator phone, and for whom. */
    public function me(Request $request): JsonResponse
    {
        return $this->data($this->status(MobileDevice::current($request)));
    }

    public function pair(Request $request): JsonResponse
    {
        $validated = $request->validate(['code' => ['required', 'string', 'max:12']]);
        $device = MobileDevice::current($request);

        if (ModeratorPairingCode::redeem($validated['code'], $device) === null) {
            throw ValidationException::withMessages([
                'code' => 'That code is wrong or has expired. Make a new one in the dashboard.',
            ]);
        }

        return $this->data($this->status($device->refresh()));
    }

    public function unpair(Request $request): JsonResponse
    {
        $device = MobileDevice::current($request);
        $device->unpair();

        return $this->data($this->status($device));
    }

    /** The FCM token the urgent alerts go to. Only a moderator phone ever sends one. */
    public function pushToken(Request $request): JsonResponse
    {
        $validated = $request->validate(['token' => ['required', 'string', 'max:255']]);

        MobileDevice::current($request)->forceFill(['push_token' => $validated['token']])->save();

        return $this->data(['stored' => true]);
    }

    /**
     * What's waiting, worst first: the same order as the dashboard. Each item
     * carries its risk band and the flagged phrases as evidence, but nothing
     * that points at a person (no IP or receipt hash).
     */
    public function queue(Request $request): JsonResponse
    {
        $page = max(1, (int) $request->query('page', 1));
        $paginator = Submission::query()
            ->pending()
            ->byRisk()
            ->paginate(self::QUEUE_PAGE_SIZE, ['id', 'content', 'image_url', 'images', 'submitted_at', 'risk_score', 'risk_flags', 'receipt_hash'], 'page', $page);

        return $this->data([
            'items' => collect($paginator->items())->map(fn (Submission $submission) => [
                'id' => $submission->id,
                'content' => $submission->content,
                'image_urls' => $submission->image_urls,
                'submitted_at' => $submission->submitted_at,
                'risk_level' => $submission->risk_level,
                'risk_flags' => (object) ($submission->risk_flags ?? []),
                'from_app' => $submission->receipt_hash !== null,
            ])->all(),
            'total' => $paginator->total(),
            'page' => $paginator->currentPage(),
            'has_more' => $paginator->hasMorePages(),
        ]);
    }

    /** @return array{paired: bool, name: ?string, rejection_reasons: list<string>} */
    private function status(?MobileDevice $device): array
    {
        $paired = $device?->isModerator() ?? false;

        return [
            'paired' => $paired,
            'name' => $paired ? $device->moderator?->name : null,
            'rejection_reasons' => SubmissionModerationController::REJECTION_REASONS,
        ];
    }
}
