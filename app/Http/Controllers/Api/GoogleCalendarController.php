<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\GoogleCalendarCredential;
use Exception;
use Google\Client as GoogleClient;
use Google\Service\Calendar as GoogleCalendar;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class GoogleCalendarController extends Controller
{
    /**
     * Generate Google OAuth authorization URL.
     *
     * This endpoint must use auth:sanctum because the ATS user ID
     * is placed inside the encrypted OAuth state.
     */
    public function connect(Request $request)
    {
        try {
            $user = $request->user();

            if (! $user) {
                return response()->json(
                    data_res(
                        401,
                        'Unauthenticated. Please send a valid Bearer token.',
                        null
                    ),
                    401
                );
            }

            $googleClient = $this->makeGoogleClient();

            /*
             * State is required because Google callback is opened through
             * the browser and normally does not carry the Bearer token.
             */
            $statePayload = [
                'user_id' => (int) $user->id,
                'nonce' => (string) Str::uuid(),
                'created_at' => now()->timestamp,
            ];

            $encryptedState = Crypt::encryptString(
                json_encode($statePayload)
            );

            $googleClient->setState($encryptedState);

            $authorizationUrl = $googleClient->createAuthUrl();

            return response()->json(
                data_res(
                    200,
                    'Google Calendar authorization URL generated successfully.',
                    [
                        'connected' => GoogleCalendarCredential::query()
                            ->where('user_id', $user->id)
                            ->exists(),

                        'authorization_url' => $authorizationUrl,
                    ]
                ),
                200
            );
        } catch (Throwable $e) {
            Log::error(
                'Google Calendar connect error: ' . $e->getMessage(),
                [
                    'user_id' => $request->user()?->id,
                    'line' => $e->getLine(),
                    'file' => $e->getFile(),
                ]
            );

            return response()->json(
                data_res(
                    500,
                    'Unable to generate Google Calendar authorization URL.',
                    null
                ),
                500
            );
        }
    }

    /**
     * Google OAuth callback.
     *
     * Do not put this route under auth:sanctum because Google opens this
     * endpoint directly in the browser.
     */
 public function callback(Request $request)
{
    try {
        if ($request->filled('error')) {
            return $this->oauthFailureResponse(
                'Google Calendar permission was denied.'
            );
        }

        if (! $request->filled('code')) {
            return $this->oauthFailureResponse(
                'Google authorization code is missing.'
            );
        }

        if (! $request->filled('state')) {
            return $this->oauthFailureResponse(
                'Google OAuth state is missing.'
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Recover authenticated ATS user
        |--------------------------------------------------------------------------
        */
        $decryptedState = Crypt::decryptString(
            $request->string('state')->toString()
        );

        $stateData = json_decode(
            $decryptedState,
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        $userId = (int) ($stateData['user_id'] ?? 0);
        $createdAt = (int) ($stateData['created_at'] ?? 0);

        if ($userId <= 0) {
            return $this->oauthFailureResponse(
                'Invalid ATS user in Google OAuth state.'
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Expire state after 30 minutes
        |--------------------------------------------------------------------------
        */
        if (
            $createdAt <= 0 ||
            now()->timestamp - $createdAt > 1800
        ) {
            return $this->oauthFailureResponse(
                'Google OAuth request has expired. Please connect again.'
            );
        }

        $googleClient = $this->makeGoogleClient();

        $token = $googleClient->fetchAccessTokenWithAuthCode(
            $request->string('code')->toString()
        );

        if (
            isset($token['error']) ||
            empty($token['access_token'])
        ) {
            $googleError = $token['error_description']
                ?? $token['error']
                ?? 'Unable to obtain Google access token.';

            Log::error(
                'Google Calendar token exchange failed.',
                [
                    'user_id' => $userId,
                    'google_response' => $token,
                ]
            );

            return $this->oauthFailureResponse($googleError);
        }

        $existingCredential = GoogleCalendarCredential::query()
            ->where('user_id', $userId)
            ->first();

        $refreshToken = $token['refresh_token']
            ?? $existingCredential?->refresh_token;

        $expiresIn = isset($token['expires_in'])
            ? (int) $token['expires_in']
            : null;

        $expiresAt = $expiresIn
            ? now()->addSeconds($expiresIn)
            : null;

        $scope = null;

        if (! empty($token['scope'])) {
            $scope = is_array($token['scope'])
                ? implode(' ', $token['scope'])
                : (string) $token['scope'];
        }

        GoogleCalendarCredential::updateOrCreate(
            [
                'user_id' => $userId,
            ],
            [
                'access_token' => $token['access_token'],
                'refresh_token' => $refreshToken,
                'token_type' => $token['token_type'] ?? 'Bearer',
                'scope' => $scope,
                'expires_at' => $expiresAt,
            ]
        );

        Log::info(
            'Google Calendar connected successfully.',
            [
                'user_id' => $userId,
                'has_refresh_token' => ! empty($refreshToken),
                'expires_at' => $expiresAt?->toDateTimeString(),
            ]
        );

        /*
        |--------------------------------------------------------------------------
        | Success page
        |--------------------------------------------------------------------------
        */
        return response(
            <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>Google Calendar Connected</title>

<style>
body{
    margin:0;
    display:flex;
    justify-content:center;
    align-items:center;
    height:100vh;
    font-family:Arial,sans-serif;
    background:#f8fafc;
}
.box{
    background:#fff;
    padding:30px;
    border-radius:10px;
    box-shadow:0 5px 20px rgba(0,0,0,.08);
    text-align:center;
}
</style>

</head>

<body>

<div class="box">
    <h2>Google Calendar Connected</h2>
    <p>You can close this window.</p>
</div>

<script>
(function () {

    try {

        if (window.opener && !window.opener.closed) {

            window.opener.postMessage({
                type: 'GOOGLE_CALENDAR_CONNECTED',
                connected: true
            }, '*');

        }

    } catch(e) {}

    setTimeout(function () {

        window.close();

    }, 1000);

})();
</script>

</body>
</html>
HTML,
            200,
            [
                'Content-Type' => 'text/html'
            ]
        );

    } catch (Throwable $e) {

        Log::error(
            'Google Calendar callback error: '.$e->getMessage(),
            [
                'line' => $e->getLine(),
                'file' => $e->getFile(),
                'state_present' => $request->filled('state'),
                'code_present' => $request->filled('code'),
            ]
        );

        return $this->oauthFailureResponse(
            'Unable to connect Google Calendar. Please try again.'
        );
    }
}

    /**
     * Check whether the authenticated user has connected Google Calendar.
     */
    public function status(Request $request)
    {
        $user = $request->user();

        if (! $user) {
            return response()->json(
                data_res(
                    401,
                    'Unauthenticated.',
                    null
                ),
                401
            );
        }

        $credential = GoogleCalendarCredential::query()
            ->where('user_id', $user->id)
            ->first();

        return response()->json(
            data_res(
                200,
                'Google Calendar connection status fetched successfully.',
                [
                    'connected' => (bool) $credential,
                    'expires_at' => $credential?->expires_at,
                    'has_refresh_token' => ! empty(
                        $credential?->refresh_token
                    ),
                ]
            ),
            200
        );
    }

    /**
     * Disconnect Google Calendar for authenticated user.
     */
    public function disconnect(Request $request)
    {
        $user = $request->user();

        if (! $user) {
            return response()->json(
                data_res(
                    401,
                    'Unauthenticated.',
                    null
                ),
                401
            );
        }

        GoogleCalendarCredential::query()
            ->where('user_id', $user->id)
            ->delete();

        return response()->json(
            data_res(
                200,
                'Google Calendar disconnected successfully.',
                [
                    'connected' => false,
                ]
            ),
            200
        );
    }

    /**
     * Configure the Google API client.
     */
    private function makeGoogleClient(): GoogleClient
    {
        $clientId = config('services.google_calendar.client_id');
        $clientSecret = config(
            'services.google_calendar.client_secret'
        );
        $redirectUri = config(
            'services.google_calendar.redirect_uri'
        );

        if (
            empty($clientId)
            || empty($clientSecret)
            || empty($redirectUri)
        ) {
            throw new Exception(
                'Google Calendar credentials are not configured.'
            );
        }

        $client = new GoogleClient();

        $client->setClientId($clientId);
        $client->setClientSecret($clientSecret);
        $client->setRedirectUri($redirectUri);

        $client->setAccessType('offline');
        $client->setPrompt('consent');
        $client->setIncludeGrantedScopes(true);

        $client->setScopes([
            GoogleCalendar::CALENDAR_EVENTS,
        ]);

        return $client;
    }

    /**
     * Successful callback:
     * - closes the popup when opened from frontend;
     * - redirects to frontend when opened in the same tab.
     */
    private function oauthSuccessResponse()
    {
        $frontendUrl = config(
            'services.google_calendar.frontend_redirect_url',
            'https://ats.workassist.tech/interviews'
        );

        $frontendOrigin = $this->getOrigin($frontendUrl);

        $safeFrontendUrl = json_encode(
            $frontendUrl,
            JSON_HEX_TAG
            | JSON_HEX_APOS
            | JSON_HEX_AMP
            | JSON_HEX_QUOT
        );

        $safeFrontendOrigin = json_encode(
            $frontendOrigin,
            JSON_HEX_TAG
            | JSON_HEX_APOS
            | JSON_HEX_AMP
            | JSON_HEX_QUOT
        );

        $html = <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0"
    >
    <title>Google Calendar Connected</title>
</head>
<body>
    <p>Google Calendar connected successfully. Redirecting...</p>

    <script>
        const frontendUrl = {$safeFrontendUrl};
        const frontendOrigin = {$safeFrontendOrigin};

        if (window.opener && !window.opener.closed) {
            window.opener.postMessage(
                {
                    type: "GOOGLE_CALENDAR_CONNECTED",
                    connected: true
                },
                frontendOrigin
            );

            window.close();

            setTimeout(function () {
                window.location.href = frontendUrl;
            }, 800);
        } else {
            window.location.href = frontendUrl;
        }
    </script>
</body>
</html>
HTML;

        return response($html, 200)
            ->header('Content-Type', 'text/html; charset=UTF-8');
    }

    /**
     * Failed callback:
     * informs parent window and redirects back to frontend.
     */
    private function oauthFailureResponse(string $message)
    {
        $frontendUrl = config(
            'services.google_calendar.frontend_redirect_url',
            'https://ats.workassist.tech/interviews'
        );

        $frontendOrigin = $this->getOrigin($frontendUrl);

        $redirectUrl = $frontendUrl
            . (str_contains($frontendUrl, '?') ? '&' : '?')
            . http_build_query([
                'google_calendar' => 'failed',
                'message' => $message,
            ]);

        $safeMessage = json_encode(
            $message,
            JSON_HEX_TAG
            | JSON_HEX_APOS
            | JSON_HEX_AMP
            | JSON_HEX_QUOT
        );

        $safeRedirectUrl = json_encode(
            $redirectUrl,
            JSON_HEX_TAG
            | JSON_HEX_APOS
            | JSON_HEX_AMP
            | JSON_HEX_QUOT
        );

        $safeFrontendOrigin = json_encode(
            $frontendOrigin,
            JSON_HEX_TAG
            | JSON_HEX_APOS
            | JSON_HEX_AMP
            | JSON_HEX_QUOT
        );

        $html = <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0"
    >
    <title>Google Calendar Connection Failed</title>
</head>
<body>
    <p>Google Calendar connection failed.</p>

    <script>
        const message = {$safeMessage};
        const redirectUrl = {$safeRedirectUrl};
        const frontendOrigin = {$safeFrontendOrigin};

        if (window.opener && !window.opener.closed) {
            window.opener.postMessage(
                {
                    type: "GOOGLE_CALENDAR_CONNECTION_FAILED",
                    connected: false,
                    message: message
                },
                frontendOrigin
            );

            window.close();

            setTimeout(function () {
                window.location.href = redirectUrl;
            }, 800);
        } else {
            window.location.href = redirectUrl;
        }
    </script>
</body>
</html>
HTML;

        return response($html, 422)
            ->header('Content-Type', 'text/html; charset=UTF-8');
    }

    /**
     * Extract protocol and host for secure postMessage target.
     */
    private function getOrigin(string $url): string
    {
        $parts = parse_url($url);

        $scheme = $parts['scheme'] ?? 'https';
        $host = $parts['host'] ?? 'ats.workassist.tech';
        $port = isset($parts['port'])
            ? ':' . $parts['port']
            : '';

        return $scheme . '://' . $host . $port;
    }
}