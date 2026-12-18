<?php

namespace App\Services\Push;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Sends data messages through Firebase Cloud Messaging (HTTP v1).
 *
 * Students are reached only through topics: their phones subscribe
 * themselves, so the server holds no token that leads from a phone to a post.
 * The one exception is paired moderator phones, whose tokens are kept so
 * self-harm alerts reach moderators and nobody else (sendToToken).
 * Google's OAuth token is a JWT signed with openssl, so no SDK is needed.
 *
 * Every failure is logged and reported as false rather than thrown: a push is
 * a courtesy, and the app polls for the same news anyway.
 */
class FcmClient
{
    public const SENT = 'sent';

    /** Google no longer knows the token (app uninstalled, data cleared): stop sending to it. */
    public const INVALID_TOKEN = 'invalid_token';

    public const FAILED = 'failed';

    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    private const SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';

    private const TOKEN_CACHE_KEY = 'push.fcm.access_token';

    /** @var array{project_id: string, client_email: string, private_key: string}|false|null */
    private array|false|null $credentials = null;

    public function __construct(private readonly ?string $credentialsPath) {}

    /** False until a readable service-account file is configured, so local and test runs send nothing. */
    public function enabled(): bool
    {
        return $this->credentials() !== null;
    }

    /**
     * @param  array<string, scalar>  $data  FCM wants every value as a string; this converts them.
     * @param  array{priority?: string, ttl?: int, collapse_key?: string}  $options
     */
    public function sendToTopic(string $topic, array $data, array $options = [], bool $validateOnly = false): bool
    {
        return $this->deliver(['topic' => $topic], $data, $options, $validateOnly) === self::SENT;
    }

    /**
     * One phone, by its FCM registration token. Only for paired moderator phones.
     *
     * @param  array<string, scalar>  $data
     * @param  array{priority?: string, ttl?: int, collapse_key?: string}  $options
     * @return self::SENT|self::INVALID_TOKEN|self::FAILED
     */
    public function sendToToken(string $deviceToken, array $data, array $options = []): string
    {
        return $this->deliver(['token' => $deviceToken], $data, $options, false);
    }

    /**
     * @param  array{topic?: string, token?: string}  $target
     * @param  array<string, scalar>  $data
     * @param  array{priority?: string, ttl?: int, collapse_key?: string}  $options
     */
    private function deliver(array $target, array $data, array $options, bool $validateOnly): string
    {
        $credentials = $this->credentials();
        if ($credentials === null) {
            return self::FAILED;
        }

        $token = $this->accessToken($credentials);
        if ($token === null) {
            return self::FAILED;
        }

        $android = array_filter([
            'priority' => $options['priority'] ?? 'normal',
            'ttl' => isset($options['ttl']) ? ((int) $options['ttl']).'s' : null,
            'collapse_key' => $options['collapse_key'] ?? null,
        ], fn ($value) => $value !== null);

        $message = $target + [
            'data' => array_map(fn ($value) => (string) $value, $data),
            'android' => $android,
        ];
        // Never log a device token; a topic name is fine.
        $where = isset($target['topic']) ? ['topic' => $target['topic']] : ['target' => 'device'];

        try {
            $response = Http::withToken($token)
                ->timeout(10)
                ->post(
                    "https://fcm.googleapis.com/v1/projects/{$credentials['project_id']}/messages:send",
                    array_filter(['message' => $message, 'validate_only' => $validateOnly ?: null]),
                );
        } catch (ConnectionException $e) {
            Log::warning('FCM unreachable', $where + ['error' => $e->getMessage()]);

            return self::FAILED;
        }

        if ($response->status() === 401) {
            // A token revoked early: the next send fetches a fresh one.
            Cache::forget(self::TOKEN_CACHE_KEY);
        }

        if ($response->successful()) {
            return self::SENT;
        }

        $errorCode = collect((array) $response->json('error.details', []))->pluck('errorCode')->filter()->first();
        if (isset($target['token']) && ($response->status() === 404 || $errorCode === 'UNREGISTERED')) {
            return self::INVALID_TOKEN;
        }

        Log::warning('FCM refused a message', $where + [
            'status' => $response->status(),
            'error' => $response->json('error.message') ?? $response->body(),
        ]);

        return self::FAILED;
    }

    /** @param  array{project_id: string, client_email: string, private_key: string}  $credentials */
    private function accessToken(array $credentials): ?string
    {
        $cached = Cache::get(self::TOKEN_CACHE_KEY);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $assertion = $this->signedJwt($credentials);
        if ($assertion === null) {
            return null;
        }

        try {
            $response = Http::asForm()->timeout(10)->post(self::TOKEN_URL, [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $assertion,
            ]);
        } catch (ConnectionException $e) {
            Log::warning('Google OAuth unreachable for FCM', ['error' => $e->getMessage()]);

            return null;
        }

        $token = $response->json('access_token');
        if (! $response->successful() || ! is_string($token) || $token === '') {
            Log::warning('Google refused the FCM service account', [
                'status' => $response->status(),
                'error' => $response->json('error_description') ?? $response->json('error') ?? $response->body(),
            ]);

            return null;
        }

        // Tokens last an hour; stop using one five minutes early.
        $lifetime = max(60, (int) $response->json('expires_in', 3600) - 300);
        Cache::put(self::TOKEN_CACHE_KEY, $token, $lifetime);

        return $token;
    }

    /** @param  array{project_id: string, client_email: string, private_key: string}  $credentials */
    private function signedJwt(array $credentials): ?string
    {
        $now = time();
        $segments = [
            self::base64Url(json_encode(['alg' => 'RS256', 'typ' => 'JWT'])),
            self::base64Url(json_encode([
                'iss' => $credentials['client_email'],
                'scope' => self::SCOPE,
                'aud' => self::TOKEN_URL,
                'iat' => $now,
                'exp' => $now + 3600,
            ])),
        ];

        $signature = '';
        $key = openssl_pkey_get_private($credentials['private_key']);
        if ($key === false || ! openssl_sign(implode('.', $segments), $signature, $key, OPENSSL_ALGO_SHA256)) {
            Log::warning('The FCM service account key could not sign a token');

            return null;
        }

        $segments[] = self::base64Url($signature);

        return implode('.', $segments);
    }

    /** @return array{project_id: string, client_email: string, private_key: string}|null */
    private function credentials(): ?array
    {
        if ($this->credentials === null) {
            $this->credentials = $this->readCredentials() ?? false;
        }

        return $this->credentials ?: null;
    }

    /** @return array{project_id: string, client_email: string, private_key: string}|null */
    private function readCredentials(): ?array
    {
        $path = (string) $this->credentialsPath;
        if ($path === '' || ! is_file($path) || ! is_readable($path)) {
            return null;
        }

        $json = json_decode((string) file_get_contents($path), true);
        foreach (['project_id', 'client_email', 'private_key'] as $field) {
            if (! is_string($json[$field] ?? null) || $json[$field] === '') {
                Log::warning("FCM service account file is missing {$field}", ['path' => $path]);

                return null;
            }
        }

        return [
            'project_id' => $json['project_id'],
            'client_email' => $json['client_email'],
            'private_key' => $json['private_key'],
        ];
    }

    private static function base64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
