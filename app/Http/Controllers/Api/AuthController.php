<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ChangePasswordRequest;
use App\Http\Requests\LoginRequest;
use App\Http\Requests\UpdateProfileRequest;
use App\Http\Requests\VerifyOtpRequest;
use App\Models\AtsCommon\AtsUserCorphiveMapping;
use App\Models\AtsCommon\AtsUserRecruiterMapping;
use App\Models\LoginOtp;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function login(LoginRequest $request)
    {
        $user = User::where('mobile_country_code', $request->mobile_country_code)
            ->where('mobile_number', $request->mobile_number)
            ->first();

        if (! $user || ! Hash::check($request->password, $user->password)) {
            throw ValidationException::withMessages([
                'mobile_number' => ['Invalid mobile number or password.'],
            ]);
        }

        if ($user->status !== 'active') {
            return response()->json([
                'message' => 'Your account is inactive.',
            ], 403);
        }

        // $otp = random_int(100000, 999999);
        $otp = '123456';

        LoginOtp::where('user_id', $user->id)
            ->whereNull('verified_at')
            ->delete();

        LoginOtp::create([
            'user_id' => $user->id,
            'mobile_country_code' => $user->mobile_country_code,
            'mobile_number' => $user->mobile_number,
            'otp' => Hash::make((string) $otp),
            'expires_at' => now()->addMinutes(5),
        ]);

        logger()->info('ATS Login OTP', [
            'mobile' => $user->mobile_country_code.$user->mobile_number,
            'otp' => $otp,
        ]);

        return response()->json([
            'message' => 'OTP sent successfully.',
            'otp_expires_in_minutes' => 5,
        ]);
    }

    //         public function login(LoginRequest $request)
    // {
    //     $user = User::where('mobile_country_code', $request->mobile_country_code)
    //         ->where('mobile_number', $request->mobile_number)
    //         ->first();

    //     if (! $user || ! Hash::check($request->password, $user->password)) {
    //         throw ValidationException::withMessages([
    //             'mobile_number' => ['Invalid mobile number or password.'],
    //         ]);
    //     }

    //     if ($user->status !== 'active') {
    //         return response()->json([
    //             'message' => 'Your account is inactive.',
    //         ], 403);
    //     }

    //     // $otp = random_int(100000, 999999);
    //     $otp = (string) random_int(100000, 999999);

    //     LoginOtp::where('user_id', $user->id)
    //         ->whereNull('verified_at')
    //         ->delete();

    //     LoginOtp::create([
    //         'user_id' => $user->id,
    //         'mobile_country_code' => $user->mobile_country_code,
    //         'mobile_number' => $user->mobile_number,
    //         'otp' => Hash::make((string) $otp),
    //         'expires_at' => now()->addMinutes(5),
    //     ]);

    //     // Send OTP using Workassist live SMS API
    //     $payload = [
    //         "apikey"     => config('services.edumarc.api_key'),
    //         "number"     => [$user->mobile_number],
    //         "message"    => "Dear User, Your verification code is {$otp}. PLEASE DO NOT SHARE IT WITH ANYONE. Thank you. Team Workassist. WRKAST",
    //         "templateId" => "1707165303280010923",
    //         "senderId"   => "WRKAST"
    //     ];

    //     $ch = curl_init("https://smsapi.edumarcsms.com/api/v1/sendsms");

    //     curl_setopt_array($ch, [
    //         CURLOPT_RETURNTRANSFER => true,
    //         CURLOPT_MAXREDIRS      => 10,
    //         CURLOPT_TIMEOUT        => 30,
    //         CURLOPT_HTTP_VERSION   => CURL_HTTP_VERSION_1_1,
    //         CURLOPT_POST           => true,
    //         CURLOPT_POSTFIELDS     => json_encode($payload),
    //         CURLOPT_HTTPHEADER     => ["Content-Type: application/json"],
    //     ]);

    //     $response = curl_exec($ch);
    //     $error = curl_error($ch);
    //     $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

    //     curl_close($ch);

    //     if ($error || $httpCode < 200 || $httpCode >= 300) {
    //         logger()->error('ATS Login OTP SMS sending failed', [
    //             'error' => $error,
    //             'http_code' => $httpCode,
    //         ]);
    //     } else {
    //         logger()->info('ATS Login OTP SMS API response', [
    //             'http_code' => $httpCode,
    //             'response' => $response,
    //         ]);
    //     }

    //     return response()->json([
    //         'message' => 'OTP sent successfully.',
    //         'otp_expires_in_minutes' => 5,
    //     ]);
    // }

    public function verifyOtp(VerifyOtpRequest $request)
    {
        $user = User::where('mobile_country_code', $request->mobile_country_code)
            ->where('mobile_number', $request->mobile_number)
            ->first();

        if (! $user) {
            throw ValidationException::withMessages([
                'mobile_number' => ['Invalid mobile number.'],
            ]);
        }

        $otpRecord = LoginOtp::where('user_id', $user->id)
            ->whereNull('verified_at')
            ->latest()
            ->first();

        if (! $otpRecord) {
            throw ValidationException::withMessages([
                'otp' => ['OTP not found. Please login again.'],
            ]);
        }

        if ($otpRecord->expires_at->isPast()) {
            throw ValidationException::withMessages([
                'otp' => ['OTP expired. Please login again.'],
            ]);
        }

        if (! Hash::check($request->otp, $otpRecord->otp)) {
            throw ValidationException::withMessages([
                'otp' => ['Invalid OTP.'],
            ]);
        }

        LoginOtp::where('mobile_country_code', $user->mobile_country_code)
            ->where('mobile_number', $user->mobile_number)
            ->delete();

        $user->load('workassistRecruiterMapping');

        $corphiveMapped = AtsUserCorphiveMapping::query()
            ->where('organization_id', $user->organization_id ?? 1)
            ->where('ats_user_id', $user->id)
            ->where('is_active', 1)
            ->whereNotNull('corphive_user_id')
            ->exists();

        $workassistStatusId = null;

        $workassistStatusName =
            optional($user->workassistRecruiterMapping)->is_active
                ? 'Active'
                : 'Inactive';

        try {
            $workassistUrl =
                env('WORKASSIST_ATS_RECRUITER_CHECK_URL');

            if (! empty($workassistUrl)) {
                $workassistResponse =
                    Http::withHeaders([
                        'authkey' => env('WORKASSIST_ATS_AUTH_KEY'),

                        'Accept' => 'application/json',
                    ])->post(
                        $workassistUrl,
                        [
                            'email' => $user->email,

                            'mobile_number' => $user->mobile_number,
                        ]
                    );

                if ($workassistResponse->successful()) {
                    $workassistResponseData =
                        $workassistResponse->json();

                    if (
                        (int) (
                            $workassistResponseData['status']
                            ?? 0
                        ) === 200
                        &&
                        ! empty(
                            $workassistResponseData['data']
                        )
                    ) {
                        $workassistRecruiter =
                            $workassistResponseData['data'];

                        $workassistStatusId =
                            $workassistRecruiter['status_id']
                            ?? null;

                        $workassistStatusName =
                            $workassistRecruiter['status_name']
                            ??
                            data_get(
                                $workassistRecruiter,
                                'status.name'
                            )
                            ??
                            match ((int) $workassistStatusId) {
                                52 => 'Active',
                                53 => 'Inactive',
                                54 => 'Blocked',
                                default => $workassistStatusName,
                            };

                        if (
                            $user->workassistRecruiterMapping
                            &&
                            $workassistStatusId !== null
                        ) {
                            $user->workassistRecruiterMapping->update([
                                'is_active' => (int) $workassistStatusId === 52,
                            ]);

                            $user->load('workassistRecruiterMapping');
                        }
                    }
                }
            }
        } catch (\Throwable $e) {
            logger()->error(
                'Workassist recruiter status fetch error: '.
                $e->getMessage()
            );
        }

        $token = $user->createToken('ats-api-token')->plainTextToken;

        return response()->json([
            'message' => 'Login successful.',
            'token' => $token,
            'user' => [
                'id' => $user->id,
                'first_name' => $user->first_name,
                'last_name' => $user->last_name,
                'full_name' => $user->full_name,
                'email' => $user->email,
                'mobile_country_code' => $user->mobile_country_code,
                'mobile_number' => $user->mobile_number,
                'avatar_url' => $this->resolvedAvatarUrl($user),
                'status' => $user->status,
                'roles' => $user->getRoleNames(),
                'permissions' => $user->getAllPermissions()->pluck('name'),
                'corphive_mapped' => $corphiveMapped,
                'workassist_user_status' => $workassistStatusName,
                'workassist' => [
                    'external_recruiter_id' => optional($user->workassistRecruiterMapping)->external_recruiter_id,
                    'auth_key' => optional($user->workassistRecruiterMapping)->external_auth_key,
                    'is_mapped' => ! empty(optional($user->workassistRecruiterMapping)->external_recruiter_id),
                    'visible_user_ids' => $user->visibleUserIds(),
                    'status_id' => $workassistStatusId,
                    'status_name' => $workassistStatusName,
                ],
            ],
        ]);
    }

    public function me(Request $request)
    {
        $user = $request->user();
        $user->load('workassistRecruiterMapping');

        $corphiveMapped = AtsUserCorphiveMapping::query()
            ->where('organization_id', $user->organization_id ?? 1)
            ->where('ats_user_id', $user->id)
            ->where('is_active', 1)
            ->whereNotNull('corphive_user_id')
            ->exists();

        $workassistStatusId = null;

        $workassistStatusName =
            optional($user->workassistRecruiterMapping)->is_active
                ? 'Active'
                : 'Inactive';

        try {
            $workassistUrl =
                env('WORKASSIST_ATS_RECRUITER_CHECK_URL');

            if (! empty($workassistUrl)) {
                $workassistResponse =
                    Http::withHeaders([
                        'authkey' => env('WORKASSIST_ATS_AUTH_KEY'),

                        'Accept' => 'application/json',
                    ])->post(
                        $workassistUrl,
                        [
                            'email' => $user->email,

                            'mobile_number' => $user->mobile_number,
                        ]
                    );

                if ($workassistResponse->successful()) {
                    $workassistResponseData =
                        $workassistResponse->json();

                    if (
                        (int) (
                            $workassistResponseData['status']
                            ?? 0
                        ) === 200
                        &&
                        ! empty(
                            $workassistResponseData['data']
                        )
                    ) {
                        $workassistRecruiter =
                            $workassistResponseData['data'];

                        $workassistStatusId =
                            $workassistRecruiter['status_id']
                            ?? null;

                        $workassistStatusName =
                            $workassistRecruiter['status_name']
                            ??
                            data_get(
                                $workassistRecruiter,
                                'status.name'
                            )
                            ??
                            match ((int) $workassistStatusId) {
                                52 => 'Active',
                                53 => 'Inactive',
                                54 => 'Blocked',
                                default => $workassistStatusName,
                            };

                        if (
                            $user->workassistRecruiterMapping
                            &&
                            $workassistStatusId !== null
                        ) {
                            $user->workassistRecruiterMapping->update([
                                'is_active' => (int) $workassistStatusId === 52,
                            ]);

                            $user->load('workassistRecruiterMapping');
                        }
                    }
                }
            }
        } catch (\Throwable $e) {
            logger()->error(
                'Workassist recruiter status fetch error: '.
                $e->getMessage()
            );
        }

        return response()->json([
            'user' => [
                'id' => $user->id,
                'first_name' => $user->first_name,
                'last_name' => $user->last_name,
                'full_name' => $user->full_name,
                'email' => $user->email,
                'mobile_country_code' => $user->mobile_country_code,
                'mobile_number' => $user->mobile_number,
                'avatar_url' => $this->resolvedAvatarUrl($user),
                'status' => $user->status,
                'roles' => $user->getRoleNames(),
                'permissions' => $user->getAllPermissions()->pluck('name'),
                'corphive_mapped' => $corphiveMapped,
                'workassist_user_status' => $workassistStatusName,
                'workassist' => [
                    'external_recruiter_id' => optional($user->workassistRecruiterMapping)->external_recruiter_id,
                    'auth_key' => optional($user->workassistRecruiterMapping)->external_auth_key,
                    'is_mapped' => ! empty(optional($user->workassistRecruiterMapping)->external_recruiter_id),
                    'visible_user_ids' => $user->visibleUserIds(),
                    'status_id' => $workassistStatusId,
                    'status_name' => $workassistStatusName,
                ],
            ],
        ]);
    }

    /**
     * Keep the existing avatar_url response key. Use the mapped Workassist
     * recruiter's profile_image only when the ATS avatar is missing.
     */
    private function resolvedAvatarUrl(User $user): ?string
    {
        $atsAvatar = $user->avatar_url;
        if (is_string($atsAvatar) && trim($atsAvatar) !== '') {
            return $atsAvatar;
        }

        try {
            $mapping = AtsUserRecruiterMapping::query()
                // ->where('organization_id', $user->organization_id) // Future scope
                ->where('ats_user_id', $user->id)
                ->whereRaw('LOWER(TRIM(external_platform)) = ?', ['workassist'])
                ->where('is_active', 1)
                ->whereNotNull('external_recruiter_id')
                ->first();

            if (! $mapping) {
                return null;
            }

            $externalRecruiterId = (int) $mapping->external_recruiter_id;
            $baseUrl = rtrim((string) env('WORKASSIST_API_URL', ''), '/');
            $authKey = (string) env('WORKASSIST_ATS_AUTH_KEY', '');
            if ($baseUrl === '' || $authKey === '') {
                Log::warning('Workassist avatar: API config missing', [
                    'ats_user_id' => $user->id,
                ]);

                return null;
            }

            // Cache successful images only; do not cache null on API failures.
            $cacheKey = 'ats_workassist_avatar_v2_'.$user->id.'_'.$externalRecruiterId;
            $cached = Cache::get($cacheKey);
            if (is_string($cached) && filter_var($cached, FILTER_VALIDATE_URL)) {
                return $cached;
            }

            $headers = ['authkey' => $authKey, 'Accept' => 'application/json'];
            $image = null;

            // Same Workassist recruiter jobs endpoint used by ATS Job List.
            $response = Http::withHeaders($headers)
                ->connectTimeout(2)->timeout(7)
                ->post($baseUrl.'/api/v1/ats/recruiter/jobs', [
                    'external_recruiter_ids' => [$externalRecruiterId],
                    'page' => 1,
                    'per_page' => 10,
                ]);

            if ($response->successful()) {
                $jobs = data_get($response->json(), 'data.jobs.data', []);
                if (is_array($jobs)) {
                    foreach ($jobs as $job) {
                        $recruiter = data_get($job, 'recruiter', []);
                        $returnedId = data_get($recruiter, 'id');
                        if ((int) $returnedId !== $externalRecruiterId) {
                            continue;
                        }
                        $candidate = data_get($recruiter, 'profile_image');
                        if (is_string($candidate) && filter_var($candidate, FILTER_VALIDATE_URL)) {
                            $image = $candidate;
                            break;
                        }
                    }
                }
            } else {
                Log::warning('Workassist avatar: jobs API failed', [
                    'ats_user_id' => $user->id,
                    'http_status' => $response->status(),
                ]);
            }

            // Secondary source: recruiter-check, only when jobs API had no image.
            if (! $image) {
                $checkUrl = (string) env('WORKASSIST_ATS_RECRUITER_CHECK_URL', '');
                if ($checkUrl !== '') {
                    $check = Http::withHeaders($headers)
                        ->connectTimeout(2)->timeout(5)
                        ->post($checkUrl, [
                            'email' => $user->email,
                            'mobile_number' => $user->mobile_number,
                        ]);
                    if ($check->successful()) {
                        $record = data_get($check->json(), 'data', []);
                        $returnedId = data_get($record, 'recruiter_id')
                            ?? data_get($record, 'id')
                            ?? data_get($record, 'recruiter.id');
                        if ((int) $returnedId === $externalRecruiterId) {
                            $candidate = data_get($record, 'profile_image')
                                ?? data_get($record, 'profile_image_url')
                                ?? data_get($record, 'recruiter.profile_image');
                            if (is_string($candidate) && filter_var($candidate, FILTER_VALIDATE_URL)) {
                                $image = $candidate;
                            }
                        }
                    }
                }
            }

            if ($image) {
                Cache::put($cacheKey, $image, now()->addMinutes(10));
            } else {
                Log::warning('Workassist avatar: no matching profile image', [
                    'ats_user_id' => $user->id,
                    'external_recruiter_id' => $externalRecruiterId,
                ]);
            }

            return $image;
        } catch (\Throwable $e) {
            Log::warning('Workassist avatar fallback failed', [
                'ats_user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json([
            'message' => 'Logged out successfully.',
        ]);
    }

    public function updateProfile(UpdateProfileRequest $request)
    {
        $user = $request->user();

        $data = $request->validated();

        if ($request->hasFile('avatar')) {
            if ($user->avatar) {
                Storage::disk('public')->delete($user->avatar);
            }

            $data['avatar'] = $request->file('avatar')->store('avatars', 'public');
        }

        $user->update($data);

        return response()->json([
            'message' => 'Profile updated successfully.',
            'user' => [
                'id' => $user->id,
                'first_name' => $user->first_name,
                'last_name' => $user->last_name,
                'full_name' => $user->full_name,
                'email' => $user->email,
                'mobile_country_code' => $user->mobile_country_code,
                'mobile_number' => $user->mobile_number,
                'avatar_url' => $this->resolvedAvatarUrl($user),
                'status' => $user->status,
                'roles' => $user->getRoleNames(),
                'permissions' => $user->getAllPermissions()->pluck('name'),
            ],
        ]);
    }

    public function changePassword(ChangePasswordRequest $request)
    {
        $request->user()->update([
            'password' => Hash::make($request->password),
        ]);

        return response()->json([
            'message' => 'Password changed successfully.',
        ]);
    }
}
