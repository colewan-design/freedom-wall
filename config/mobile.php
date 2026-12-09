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

];
