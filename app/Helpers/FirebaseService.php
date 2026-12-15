<?php

namespace App\Helpers;

use Google\Auth\Credentials\ServiceAccountCredentials;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Sends pushes through Firebase Cloud Messaging, with the service account in FIREBASE_CREDENTIALS (relative to the
 * app's root), e.g. to the admin web app.
 */
class FirebaseService
{
    private const TOKEN_CACHE_KEY = 'firebase_access_token';
    private const TOKEN_CACHE_TTL = 3000; // 50 minutes (tokens are valid for an hour)

    /**
     * @param array $message An FCM v1 message: `token`, `notification`, `data`
     *
     * @return void
     */
    public static function send(array $message): void
    {
        $credentials = self::credentials();

        $response = Http::withToken(self::accessToken($credentials))
            ->connectTimeout(5)
            ->timeout(10)
            ->post("https://fcm.googleapis.com/v1/projects/{$credentials['project_id']}/messages:send", [
                'message' => $message,
            ]);

        if ($response->failed()) {
            Log::error('FCM push failed', [
                'body' => $message['notification']['body'] ?? null,
                'status' => $response->status(),
                'error' => $response->body(),
            ]);
        }
    }

    /**
     * @return array
     */
    private static function credentials(): array
    {
        $path = base_path(env('FIREBASE_CREDENTIALS', 'storage/app/firebase-auth.json'));

        if (!file_exists($path)) {
            throw new \RuntimeException("Firebase service account file not found at: {$path}");
        }

        return json_decode(file_get_contents($path), true);
    }

    /**
     * @param array $credentials
     *
     * @return string
     */
    private static function accessToken(array $credentials): string
    {
        // Per service account, so a changed key doesn't use the old one's token
        return Cache::remember(self::TOKEN_CACHE_KEY . ':' . $credentials['client_email'], self::TOKEN_CACHE_TTL, function () use ($credentials) {
            $token = (new ServiceAccountCredentials(['https://www.googleapis.com/auth/firebase.messaging'], $credentials))
                ->fetchAuthToken();

            if (!isset($token['access_token'])) {
                throw new \RuntimeException('Failed to retrieve access token from Firebase');
            }

            return $token['access_token'];
        });
    }
}
