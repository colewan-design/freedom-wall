<?php

namespace App\Services;

use App\Mail\NewUserRegisteredMail;
use App\Models\User;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Emails the site admin (config mail.admin_address) about each new account.
 * A mail failure is reported but never stops the sign-up.
 */
class NewUserAlert
{
    /** @param 'email'|'google' $via */
    public static function send(User $user, string $via): void
    {
        $to = config('mail.admin_address');

        if (! $to) {
            return;
        }

        try {
            Mail::to($to)->send(new NewUserRegisteredMail($user, $via));
        } catch (Throwable $e) {
            report($e);
        }
    }
}
