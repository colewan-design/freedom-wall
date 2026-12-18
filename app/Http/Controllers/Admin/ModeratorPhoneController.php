<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\MobileDevice;
use App\Models\ModeratorPairingCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The dashboard's "Moderator phones" panel: make a pairing code, see which
 * phones moderate, and take one away (a lost phone stops getting alerts).
 */
class ModeratorPhoneController extends Controller
{
    public function index(): JsonResponse
    {
        $phones = MobileDevice::query()
            ->whereNotNull('moderator_user_id')
            ->with('moderator:id,name')
            ->orderByDesc('moderator_paired_at')
            ->get();

        return response()->json([
            'items' => $phones->map(fn (MobileDevice $phone) => [
                'id' => $phone->id,
                'moderator' => $phone->moderator?->name,
                'paired_at' => $phone->moderator_paired_at,
                'last_seen_at' => $phone->last_seen_at,
                'app_version_code' => $phone->app_version_code,
                // Whether alerts can reach it: the app sends its token after pairing.
                'gets_alerts' => $phone->push_token !== null,
            ])->all(),
        ]);
    }

    /** A six-digit code for the signed-in admin, good for ten minutes and one phone. */
    public function code(Request $request): JsonResponse
    {
        [$code, $row] = ModeratorPairingCode::issueFor($request->user());

        return response()->json([
            'code' => $code,
            'expires_at' => $row->expires_at,
            'minutes' => ModeratorPairingCode::LIFETIME_MINUTES,
        ]);
    }

    public function destroy(MobileDevice $device): JsonResponse
    {
        $device->unpair();

        return response()->json(['removed' => true]);
    }
}
