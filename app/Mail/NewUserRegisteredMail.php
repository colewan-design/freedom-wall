<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class NewUserRegisteredMail extends Mailable
{
    use Queueable, SerializesModels;

    /** @param 'email'|'google' $via how the account was made */
    public function __construct(
        public User $user,
        public string $via,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "New sign-up: {$this->user->name} (@{$this->user->username})");
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.new-user-registered', with: [
            'user' => $this->user,
            'method' => $this->via === 'google' ? 'Google sign-in' : 'Email and password',
            'joinedAt' => $this->user->created_at?->timezone('Asia/Manila')->format('M j, Y g:i A').' (PH time)',
            'totalUsers' => User::count(),
            'profileUrl' => route('profile.show', $this->user),
        ]);
    }
}
