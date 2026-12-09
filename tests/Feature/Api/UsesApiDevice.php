<?php

namespace Tests\Feature\Api;

use App\Models\MobileDevice;
use App\Models\Submission;

/** A checked-in phone and a few wall fixtures for the /api/v1 tests. */
trait UsesApiDevice
{
    /** @return array{0: MobileDevice, 1: array<string, string>} the device and the headers it signs requests with */
    protected function phone(): array
    {
        [$device, $key] = MobileDevice::register('ip-hash', 7);

        return [$device, [
            'X-FW-Device' => $device->device_id,
            'X-FW-Device-Key' => $key,
            'User-Agent' => 'FreedomWall-Android/1.0.0 (7; Android 14)',
        ]];
    }

    /** @return array<string, string> */
    protected function phoneHeaders(): array
    {
        return $this->phone()[1];
    }

    /** @param array<string, mixed> $attributes */
    protected function approvedPost(array $attributes = []): Submission
    {
        $post = new Submission;
        $post->forceFill([
            'content' => 'Library aircon is broken again. #rant',
            'ip_hash' => 'ip-hash',
            'status' => 'approved',
            'reviewed_at' => now(),
            ...$attributes,
        ])->save();

        return $post->refresh();
    }
}
