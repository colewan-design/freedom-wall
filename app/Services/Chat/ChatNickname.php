<?php

namespace App\Services\Chat;

use App\Models\MobileDevice;
use Illuminate\Http\Request;

/**
 * The name someone goes by in the chat room. The website keeps it in the
 * session; the app keeps it on the device record. Either way a newcomer gets a
 * random two-word name until they choose one.
 */
class ChatNickname
{
    private const SESSION_KEY = 'chat_nickname';

    private const ADJECTIVES = [
        'Amber', 'Brave', 'Calm', 'Clever', 'Comet', 'Coral', 'Echo', 'Golden',
        'Jade', 'Lucky', 'Mellow', 'Nova', 'Quiet', 'River', 'Silver', 'Solar',
    ];

    private const NOUNS = [
        'Breeze', 'Cedar', 'Cloud', 'Falcon', 'Harbor', 'Lantern', 'Maple', 'Orbit',
        'Otter', 'Panda', 'Pebble', 'Quill', 'Raven', 'Tiger', 'Willow', 'Zephyr',
    ];

    public static function for(Request $request): string
    {
        if ($device = MobileDevice::current($request)) {
            if (blank($device->chat_nickname)) {
                $device->forceFill(['chat_nickname' => self::generate()])->save();
            }

            return (string) $device->chat_nickname;
        }

        if ($request->session()->has(self::SESSION_KEY)) {
            return (string) $request->session()->get(self::SESSION_KEY);
        }

        $nickname = self::generate();
        $request->session()->put(self::SESSION_KEY, $nickname);

        return $nickname;
    }

    public static function set(Request $request, string $nickname): void
    {
        if ($device = MobileDevice::current($request)) {
            $device->forceFill(['chat_nickname' => $nickname])->save();

            return;
        }

        $request->session()->put(self::SESSION_KEY, $nickname);
    }

    private static function generate(): string
    {
        return self::ADJECTIVES[array_rand(self::ADJECTIVES)]
            .self::NOUNS[array_rand(self::NOUNS)]
            .random_int(10, 99);
    }
}
