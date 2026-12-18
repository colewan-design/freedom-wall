<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Oldest supported app build
    |--------------------------------------------------------------------------
    |
    | Below this versionCode the Android app refuses to run and sends the
    | student to /app for a new build. Raise it only when an old build would
    | actually break: some students never update.
    |
    */

    'min_version_code' => (int) env('MOBILE_MIN_VERSION_CODE', 1),

    /*
    |--------------------------------------------------------------------------
    | Release signing certificate
    |--------------------------------------------------------------------------
    |
    | SHA-256 of the certificate every release APK is signed with, as keytool
    | and apksigner print it. /app publishes it so a first install can be
    | checked; Android itself refuses updates signed with anything else. It is
    | the app's identity for good: it only changes if the keystore is lost.
    |
    */

    'signing_certificate_sha256' => env(
        'MOBILE_SIGNING_CERT_SHA256',
        '8C:40:86:D2:F8:07:1B:E4:D9:E8:12:30:AE:06:CC:D7:BF:9A:17:A2:0B:5B:62:F5:E9:15:7D:D1:A8:41:F8:67',
    ),

    /*
    |--------------------------------------------------------------------------
    | Notice
    |--------------------------------------------------------------------------
    |
    | A banner the app shows at the top of the wall, e.g. "Posting is paused
    | while reports settle." Blank shows nothing.
    |
    */

    'notice' => env('MOBILE_NOTICE'),

    /*
    |--------------------------------------------------------------------------
    | Rules
    |--------------------------------------------------------------------------
    |
    | The "Before you post" list, word for word as the wall's rail shows it.
    |
    */

    'rules' => [
        ['title' => 'Be respectful.', 'body' => 'No hate, harassment, or personal attacks.'],
        ['title' => 'Keep names out of it.', 'body' => 'Protect yourself and everyone else.'],
        ['title' => 'Keep it real.', 'body' => 'Genuine thoughts beat ragebait.'],
        ['title' => 'Every post is read.', 'body' => 'A human reviews it before it goes live.'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Push notifications (Firebase Cloud Messaging)
    |--------------------------------------------------------------------------
    |
    | credentials: absolute path to the Firebase service-account JSON
    | (Firebase console → Project settings → Service accounts → Generate new
    | private key). Keep it outside the web root and out of git, readable by
    | the PHP user only. Blank turns push off; the app still polls.
    |
    | The wall digest ("new posts on the wall") goes out at most every
    | wall_digest_minutes, and leaves posts younger than wall_settle_seconds
    | for the next run so one moderation session becomes one message.
    |
    */

    'push' => [
        'credentials' => env('FCM_CREDENTIALS'),
        'wall_digest_minutes' => (int) env('PUSH_WALL_DIGEST_MINUTES', 15),
        'wall_settle_seconds' => (int) env('PUSH_WALL_SETTLE_SECONDS', 60),
    ],

];
