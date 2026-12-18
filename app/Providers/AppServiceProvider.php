<?php

namespace App\Providers;

use App\Models\MobileDevice;
use App\Services\Push\FcmClient;
use App\Support\ClientKey;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Auth\Middleware\RedirectIfAuthenticated;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(FcmClient::class, fn () => new FcmClient(config('mobile.push.credentials')));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Vite::prefetch(concurrency: 3);

        RedirectIfAuthenticated::redirectUsing(fn (Request $request) => $request->user()?->role === 'admin'
            ? route('admin.dashboard')
            : route('feed'));

        Authenticate::redirectUsing(fn (Request $request) => $request->routeIs('admin.*')
            ? route('admin.login')
            : route('login'));

        // Limits that count per visitor key on ClientKey: the session on the
        // website, the phone in the app (API requests have no session).
        //
        // Limits that count per IP on the website count per phone in the app,
        // with a looser per-IP backstop. Hundreds of students share one IP on
        // campus Wi-Fi, and a phone already cost a Turnstile solve to exist.
        RateLimiter::for('submission', fn (Request $request) => $this->perIp($request, 5, 3, 30));

        RateLimiter::for('submission-vote', function (Request $request) {
            return Limit::perMinute(60)->by($request->ip().'|'.ClientKey::for($request));
        });

        RateLimiter::for('submission-report', fn (Request $request) => $this->perIp($request, 10, 6, 60));

        RateLimiter::for('chat-message', function (Request $request) {
            return Limit::perMinute(8)->by($request->ip().'|'.ClientKey::for($request));
        });

        RateLimiter::for('chat-nickname', function (Request $request) {
            return Limit::perMinutes(5, 5)->by($request->ip().'|'.ClientKey::for($request));
        });

        RateLimiter::for('register', function (Request $request) {
            return Limit::perMinutes(10, 3)->by($request->ip());
        });

        // A new phone identity costs a Turnstile solve; this only stops one
        // network minting them in bulk. Kept loose for the campus Wi-Fi.
        RateLimiter::for('device-register', function (Request $request) {
            return [
                Limit::perMinute(20)->by('device-register:'.$request->ip()),
                Limit::perHour(300)->by('device-register-hour:'.$request->ip()),
            ];
        });

        RateLimiter::for('direct-message', function (Request $request) {
            return Limit::perMinute(20)->by('dm|'.$request->user()->id);
        });

        // The forum is public and unmoderated up front, so the write paths are
        // held tighter than the read ones. Starting a thread is the loudest
        // action on the site; replying is a conversation and gets more room.
        RateLimiter::for('thread', fn (Request $request) => $this->perIp($request, 10, 3, 30));

        RateLimiter::for('thread-reply', function (Request $request) {
            return Limit::perMinute(10)->by($request->ip().'|'.ClientKey::for($request));
        });

        RateLimiter::for('thread-vote', function (Request $request) {
            return Limit::perMinute(60)->by($request->ip().'|'.ClientKey::for($request));
        });

        RateLimiter::for('thread-report', fn (Request $request) => $this->perIp($request, 10, 6, 60));

        RateLimiter::for('chat-report', fn (Request $request) => $this->perIp($request, 10, 6, 60));

        // Comments on wall posts go live without review, so they are held to
        // the forum's reply limits rather than the looser vote ones.
        RateLimiter::for('wall-comment', function (Request $request) {
            return Limit::perMinute(10)->by($request->ip().'|'.ClientKey::for($request));
        });

        RateLimiter::for('wall-comment-vote', function (Request $request) {
            return Limit::perMinute(60)->by($request->ip().'|'.ClientKey::for($request));
        });

        RateLimiter::for('wall-comment-report', fn (Request $request) => $this->perIp($request, 10, 6, 60));

        // Six digits are a million guesses: a handful per phone (and a few
        // more per network) in ten minutes keeps that out of reach.
        RateLimiter::for('moderator-pair', fn (Request $request) => $this->perIp($request, 10, 5, 20));

        RateLimiter::for('mute', function (Request $request) {
            return Limit::perMinute(20)->by($request->ip().'|'.ClientKey::for($request));
        });

        // JobRadar. Sharing a link lands in a moderated queue, so it is held
        // about as tight as a wall submission; monitors re-scan the board on
        // every save, which is the expensive part.
        RateLimiter::for('job-share', function (Request $request) {
            return Limit::perMinutes(10, 5)->by($request->ip());
        });

        RateLimiter::for('job-report', function (Request $request) {
            return Limit::perMinutes(10, 6)->by($request->ip());
        });

        RateLimiter::for('job-monitor', function (Request $request) {
            return Limit::perMinute(10)->by('job-monitor|'.$request->user()?->id);
        });
    }

    /**
     * `$perVisitor` per `$minutes` per IP on the website. In the app the same
     * allowance is per phone, with `$perIpBackstop` per IP behind it.
     *
     * @return Limit|list<Limit>
     */
    private function perIp(Request $request, int $minutes, int $perVisitor, int $perIpBackstop): Limit|array
    {
        if ($device = MobileDevice::current($request)) {
            return [
                Limit::perMinutes($minutes, $perVisitor)->by('device:'.$device->device_id),
                Limit::perMinutes($minutes, $perIpBackstop)->by('ip:'.$request->ip()),
            ];
        }

        return Limit::perMinutes($minutes, $perVisitor)->by($request->ip());
    }
}
