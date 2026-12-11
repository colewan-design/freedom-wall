<?php

namespace Tests\Feature\Auth;

use App\Mail\NewUserRegisteredMail;
use App\Models\User;
use App\Services\NewUserAlert;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as GoogleUser;
use RuntimeException;
use Tests\TestCase;

class NewUserAlertTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 'admin@example.com';

    protected function setUp(): void
    {
        parent::setUp();

        config(['mail.admin_address' => self::ADMIN]);
    }

    public function test_form_sign_up_emails_the_admin(): void
    {
        Mail::fake();

        $this->post('/register', [
            'name' => 'Juan Dela Cruz',
            'username' => 'juan',
            'email' => 'juan@example.com',
            'password' => 'correct-horse-battery',
            'password_confirmation' => 'correct-horse-battery',
        ])->assertRedirect(route('verification.notice'));

        Mail::assertSent(NewUserRegisteredMail::class, fn (NewUserRegisteredMail $mail) => $mail->hasTo(self::ADMIN)
            && $mail->user->username === 'juan'
            && $mail->via === 'email');
        Mail::assertSentCount(1);
    }

    public function test_first_google_sign_in_emails_the_admin(): void
    {
        Mail::fake();
        $this->fakeGoogleUser('g-123', 'Maria Clara', 'maria@example.com');

        $this->get('/auth/google/callback')->assertRedirect(route('feed'));

        Mail::assertSent(NewUserRegisteredMail::class, fn (NewUserRegisteredMail $mail) => $mail->hasTo(self::ADMIN)
            && $mail->user->email === 'maria@example.com'
            && $mail->via === 'google');
    }

    public function test_returning_google_user_does_not_email_the_admin(): void
    {
        Mail::fake();
        User::factory()->create(['email' => 'maria@example.com', 'google_id' => 'g-123']);
        $this->fakeGoogleUser('g-123', 'Maria Clara', 'maria@example.com');

        $this->get('/auth/google/callback')->assertRedirect(route('feed'));

        Mail::assertNotSent(NewUserRegisteredMail::class);
    }

    public function test_nothing_is_sent_without_an_admin_address(): void
    {
        Mail::fake();
        config(['mail.admin_address' => null]);

        NewUserAlert::send(User::factory()->create(), 'email');

        Mail::assertNothingSent();
    }

    public function test_a_mail_failure_is_reported_not_thrown(): void
    {
        Exceptions::fake();
        Mail::shouldReceive('to')->andThrow(new RuntimeException('SMTP down'));

        NewUserAlert::send(User::factory()->create(), 'email');

        Exceptions::assertReported(RuntimeException::class);
    }

    public function test_the_email_shows_who_signed_up(): void
    {
        $user = User::factory()->create(['name' => 'Juan Dela Cruz', 'username' => 'juan', 'email' => 'juan@example.com']);

        $mail = new NewUserRegisteredMail($user, 'google');

        $mail->assertHasSubject('New sign-up: Juan Dela Cruz (@juan)');
        $mail->assertSeeInHtml('juan@example.com');
        $mail->assertSeeInHtml('Google sign-in');
        $mail->assertSeeInHtml(route('profile.show', $user));
    }

    private function fakeGoogleUser(string $id, string $name, string $email): void
    {
        $googleUser = (new GoogleUser)->map(['id' => $id, 'name' => $name, 'email' => $email, 'nickname' => null]);

        Socialite::shouldReceive('driver->user')->andReturn($googleUser);
    }
}
