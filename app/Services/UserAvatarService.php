<?php

namespace App\Services;

use App\Models\User;

class UserAvatarService
{
    public function resolvedAvatarUrl(User $user): ?string
    {
        $atsAvatar = $user->avatar_url;
        if (is_string($atsAvatar) && trim($atsAvatar) !== '') {
            return $atsAvatar;
        }

        try {
            $mapping = \App\Models\AtsCommon\AtsUserRecruiterMapping::query()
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
                \Illuminate\Support\Facades\Log::warning('Workassist avatar: API config missing', [
                    'ats_user_id' => $user->id,
                ]);
                return null;
            }

            // Cache successful images only; do not cache null on API failures.
            $cacheKey = 'ats_workassist_avatar_v2_' . $user->id . '_' . $externalRecruiterId;
            $cached = \Illuminate\Support\Facades\Cache::get($cacheKey);
            if (is_string($cached) && filter_var($cached, FILTER_VALIDATE_URL)) {
                return $cached;
            }

            $headers = ['authkey' => $authKey, 'Accept' => 'application/json'];
            $image = null;

            // Same Workassist recruiter jobs endpoint used by ATS Job List.
            $response = \Illuminate\Support\Facades\Http::withHeaders($headers)
                ->connectTimeout(2)->timeout(7)
                ->post($baseUrl . '/api/v1/ats/recruiter/jobs', [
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
                \Illuminate\Support\Facades\Log::warning('Workassist avatar: jobs API failed', [
                    'ats_user_id' => $user->id,
                    'http_status' => $response->status(),
                ]);
            }

            // Secondary source: recruiter-check, only when jobs API had no image.
            if (! $image) {
                $checkUrl = (string) env('WORKASSIST_ATS_RECRUITER_CHECK_URL', '');
                if ($checkUrl !== '') {
                    $check = \Illuminate\Support\Facades\Http::withHeaders($headers)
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
                \Illuminate\Support\Facades\Cache::put($cacheKey, $image, now()->addHours(24));
            } else {
                \Illuminate\Support\Facades\Log::warning('Workassist avatar: no matching profile image', [
                    'ats_user_id' => $user->id,
                    'external_recruiter_id' => $externalRecruiterId,
                ]);
            }

            return $image;
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Workassist avatar fallback failed', [
                'ats_user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }
    public function cachedAvatarUrl(User $user): ?string
{
    // Priority 1: ATS local profile image.
    $atsAvatar = $user->avatar_url;

    if (is_string($atsAvatar) && trim($atsAvatar) !== '') {
        return $atsAvatar;
    }

    // Avoid repeated lookups for the same user within one request.
    $requestKey = 'resolved_recruiter_avatar_' . $user->id;

    if (request()->attributes->has($requestKey)) {
        return request()->attributes->get($requestKey);
    }

    $image = null;

    try {
        $mapping = \App\Models\AtsCommon\AtsUserRecruiterMapping::query()
            ->where('ats_user_id', $user->id)
            ->whereRaw('LOWER(TRIM(external_platform)) = ?', ['workassist'])
            ->where('is_active', 1)
            ->whereNotNull('external_recruiter_id')
            ->first();

        if ($mapping) {
            $cacheKey = 'ats_workassist_avatar_v2_'
                . $user->id . '_'
                . (int) $mapping->external_recruiter_id;

            $cached = \Illuminate\Support\Facades\Cache::get($cacheKey);

            if (
                is_string($cached)
                && filter_var($cached, FILTER_VALIDATE_URL)
            ) {
                $image = $cached;
            }
        }
    } catch (\Throwable $e) {
        $image = null;
    }

    // Store both successful and null results for this request.
    request()->attributes->set($requestKey, $image);

    return $image;
}
}
