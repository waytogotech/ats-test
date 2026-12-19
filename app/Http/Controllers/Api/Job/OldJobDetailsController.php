<?php

namespace App\Http\Controllers\Api\Job;

use App\Http\Controllers\Controller;
use App\Models\AtsCommon\AtsJobMapping;
use App\Models\AtsCommon\AtsUserRecruiterMapping;
use App\Models\Candidates\CandidatePipelineMapping;
use App\Models\Job\JobBasicDetail;
use App\Models\Job\JobPrimaryResponsibilityDetail;
use App\Models\Job\JobRoleSpecific;
use App\Models\Job\JobScreeningOption;
use App\Models\Job\JobScreeningQuestion;
use App\Models\Job\JobWorkLevel;
use App\Models\Pipeline\JobPipelineMapping;
use App\Models\Pipeline\Pipeline;
use App\Models\Recruiter\Recruiter;
use App\Models\User;
use Carbon\Carbon;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use App\Models\Company\AtsCompany;
use App\Models\Company\AtsCompanyHrContact;
use App\Models\Job\AtsJobCompanyDetail;
use App\Models\Job\AtsJobInternalRecruiterResponsibility;

use Illuminate\Support\Facades\Cache;
use App\Services\AuditLogService;
use App\Services\AtsNotificationService;

class JobDetailsController extends Controller
{

private function getJobApprovalNotificationUserIds(
    JobBasicDetail $job
): array {
    $organizationId =
        User::query()
            ->where(
                'id',
                $job->recruiter_id
            )
            ->value(
                'organization_id'
            )
        ?? 1;

    $jobApprovalUserIds =
        AtsJobInternalRecruiterResponsibility::query()
            ->where(
                'job_basic_detail_id',
                $job->id
            )
            ->where(
                'job_approval',
                true
            )
            ->pluck(
                'user_id'
            )
            ->filter()
            ->map(
                fn ($userId) =>
                    (int) $userId
            )
            ->unique()
            ->values();

    $superAdminUserIds =
        User::query()
            ->where(
                'organization_id',
                $organizationId
            )
            ->whereHas(
                'roles',
                function ($query) {
                    $query->where(
                        'name',
                        'super-admin'
                    );
                }
            )
            ->pluck(
                'id'
            )
            ->filter()
            ->map(
                fn ($userId) =>
                    (int) $userId
            )
            ->unique()
            ->values();

    return $jobApprovalUserIds
        ->merge(
            $superAdminUserIds
        )
        ->unique()
        ->values()
        ->all();
}

private function sendJobApprovalNotification(
    JobBasicDetail $job,
    string $type,
    string $title,
    string $message,
    User $actor
): void {
    $recipientUserIds =
        $this->getJobApprovalNotificationUserIds(
            $job
        );

    if (empty($recipientUserIds)) {
        return;
    }

    $workassistJobId =
        AtsJobMapping::query()
            ->where(
                'ats_job_id',
                $job->id
            )
            ->where(
                'external_platform',
                'workassist'
            )
            ->whereNotNull(
                'external_job_id'
            )
            ->value(
                'external_job_id'
            );

    AtsNotificationService::sendToUsers(
        userIds:
            $recipientUserIds,

        module:
            'jobs',

        process:
            'job_approval',

        type:
            $type,

        title:
            $title,

        message:
            $message,

        entityType:
            'job',

        entityId:
            (int) $job->id,

        data: [
            'job_id' =>
                (int) $job->id,

            'workassist_job_id' =>
                $workassistJobId
                    ? (int) $workassistJobId
                    : null,

            'job_title' =>
                $job->job_title,

            'job_source' =>
                'ats_posted_workassist_job',

            'recruiter_id' =>
                $job->recruiter_id
                    ? (int) $job->recruiter_id
                    : null,
        ],

        redirectData: [
            'module' =>
                'jobs',

            'screen' =>
                'job_preview',

            'job_id' =>
                (int) $job->id,

            'workassist_job_id' =>
                $workassistJobId
                    ? (int) $workassistJobId
                    : null,

            'job_source' =>
                'ats_posted_workassist_job',

            'tab' =>
                'approval',
        ],

        organizationId:
            $actor->organization_id
            ?? 1,

        createdBy:
            (int) $actor->id
    );
}

// public function job_list(Request $request)
// {
//     try {
//         $user = $request->user();
//         $isSuperAdmin = $user->hasRole('super-admin');
//         $jobSource = $request->input('job_source');
//         // Preserve the existing source-filter payloads used by the ATS tab.
//         $atsSourceFilter = $request->input('job_source_filter', 'ats_all');
//         if (in_array($jobSource, ['ats_jobs_only', 'ats_posted_workassist_job'], true)) {
//             $atsSourceFilter = $jobSource;
//             $jobSource = 'ats_all';
//         }

//         if ($jobSource === 'workassist_job') {
//             $visibleUserIds = $isSuperAdmin
//                 ? User::where('organization_id', $user->organization_id)->pluck('id')->all()
//                 : [(int) $user->id];

//             $selectedDepartmentIds = collect($request->input('department_ids', []))
//                 ->when($request->filled('department_id'), fn ($ids) => $ids->push($request->department_id))
//                 ->filter()->map(fn ($id) => (int) $id)->unique()->values();

//             $departmentUserIds = $visibleUserIds;
//             if ($selectedDepartmentIds->isNotEmpty()) {
//                 $departmentUserIds = User::whereIn('id', $visibleUserIds)
//                     ->whereHas('departments', fn ($q) => $q->whereIn('departments.id', $selectedDepartmentIds->all()))
//                     ->pluck('id')->all();
//             }

//             $recruiterMappings = AtsUserRecruiterMapping::query()
//                 ->where('organization_id', $user->organization_id)
//                 ->whereIn('ats_user_id', $departmentUserIds)
//                 ->where('external_platform', 'workassist')
//                 ->where('is_active', true)->whereNotNull('external_recruiter_id')->get();
//             $externalRecruiterIds = $recruiterMappings->pluck('external_recruiter_id')
//                 ->map(fn ($id) => (int) $id)->filter()->unique()->values()->all();

//             $excludeExternalJobIds = $this->atsWorkassistJobMappingQuery()
//                 ->where('sync_status', 'published')->whereNotNull('external_job_id')
//                 ->distinct()->pluck('external_job_id')->map(fn ($id) => (int) $id)->all();

//             $page = max((int) $request->get('page', 1), 1);
//             $perPage = max((int) $request->get('per_page', 10), 1);

//             // Default request: latest 10 jobs. Filters are applied in Workassist before pagination.
//             $sortBy = $request->input('sort_by') ?: 'new_to_old';
//             $workassistPayload = [
//                 'job_source' => 'workassist_job',
//                 'external_recruiter_ids' => $externalRecruiterIds ?: [-1],
//                 'shared_external_job_ids' => [],
//                 'exclude_external_job_ids' => $excludeExternalJobIds,
//                 'location_id' => $request->location_id,
//                 'search' => $request->search,
//                 'job_title' => $request->job_title,
//                 'industry_id' => $request->industry_id,
//                 'specialization_id' => $request->specialization_id,
//                 'job_type' => $request->job_type,
//                 'job_type_id' => $request->job_type_id,
//                 'status_id' => $request->filled('status_id') ? (int) $request->status_id : null,
//                 'status_name' => $request->status_name,
//                 'recruiter_id' => $isSuperAdmin && $request->filled('recruiter_id') ? (int) $request->recruiter_id : null,
//                 'location' => $request->location,
//                 'from_date' => $request->from_date,
//                 'to_date' => $request->to_date,
//                 'sort_by' => $sortBy,
//                 'per_page' => $perPage,
//                 'page' => $page,
//             ];

//             $response = Http::connectTimeout(5)->timeout(60)->retry(2, 1000)
//                 ->withHeaders([
//                     'authkey' => env('WORKASSIST_ATS_AUTH_KEY', 'yPehu2u7yBe9eguuyAeAugeHaQynuRuyuvyp'),
//                     'Accept' => 'application/json',
//                 ])->post(rtrim(env('WORKASSIST_API_URL'), '/') . '/api/v1/ats/recruiter/jobs', $workassistPayload);
//             if (! $response->successful() || ! is_array(data_get($response->json(), 'data.jobs.data'))) {
//                 throw new Exception('Unable to fetch jobs from Workassist.');
//             }
//             $responseData = $response->json();
//             $masterData = data_get($responseData, 'data.master_data', []);
//             $masterRecruiterIds = collect($masterData['recruiters'] ?? [])->pluck('id')->map(fn ($id) => (int) $id)->all();
//             $masterUserIds = $recruiterMappings->filter(fn ($m) => in_array((int) $m->external_recruiter_id, $masterRecruiterIds, true))->pluck('ats_user_id')->unique()->all();
//             $masterData['departments'] = User::with('departments:id,name')->whereIn('id', $masterUserIds)->get()
//                 ->flatMap(fn ($u) => $u->departments)->unique('id')->map(fn ($d) => ['id' => $d->id, 'name' => $d->name])->values()->all();
//             unset($masterData['job_source'], $masterData['companies'], $masterData['other_recruiters_visibility_all']);
//             if (! $isSuperAdmin) {
//                 unset($masterData['recruiters']);
//             }
//             if ($request->filled('location_search')) {
//                 $masterData['locations'] = collect($masterData['locations'] ?? [])
//                     ->filter(fn ($location) => stripos($location['name'] ?? $location['city_name'] ?? '', trim((string) $request->location_search)) !== false)->values()->all();
//             }
//             $mappedJobs = collect(data_get($responseData, 'data.jobs.data', []))->map(function ($job) use ($isSuperAdmin) {
//                 $job['id'] = $this->getWorkassistJobIdFromApiJob($job);
//                 $job['workassist_job_id'] = $job['id'];
//                 $job['ats_job_id'] = null;
//                 $job['job_source'] = 'workassist_job';
//                 $job['is_workassist_job'] = true;
//                 $job['is_ats_posted_job'] = false;
//                 $job['is_ats_job_only'] = false;
//                 $job['status_change_allowed'] = false;
//                 $job['edit_allowed'] = $isSuperAdmin;
//                 $job['company_module'] = null;
//                 $job['is_pipeline_aligned'] = false;
//                 $job['pipeline_details'] = null;
//                 if (is_array($job['approved_by'] ?? null)) {
//                     $job['approved_by']['designation'] = $job['approved_by']['designation'] ?? [];
//                 }
//                 return $job;
//             })->values()->all();
//         // Trim only unused display fields; preserve all existing boolean flags.
//         $mappedJobs = collect($mappedJobs)->map(function ($job) {
//             $job['company_name'] = data_get($job, 'company_module.company.name')
//                     ?? data_get($job, 'company_module.company.company_name')
//                 ?? data_get($job, 'company_module.company_name')
//                 ?? data_get($job, 'company_name')
//                 ?? data_get($job, 'recruiter.company_name');

//             $fields = [
//                 'id', 'ats_job_id', 'workassist_job_id', 'job_source',
//                 'job_title', 'slug', 'industry_id', 'industry_name', 'specialization_id', 'specialization_name', 'recruiter_id', 'recruiter',
//                 'locations', 'location', 'experience', 'applications_count',
//                 'is_pipeline_aligned', 'pipeline_details',
//                 'status_id', 'status_name', 'change_status',
//                 'status_change_allowed', 'edit_allowed', 'approved_by',
//                 'created_on', 'created_at', 'job_post_date',
//                 'job_type', 'job_type_id', 'department_ids',
//                 'company_name', 'company_module',
//             ];

//             // Never drop any existing true/false flag, regardless of its name.
//             foreach ($job as $key => $value) {
//                 if (is_bool($value)) {
//                     $fields[] = $key;
//                 }
//             }

//             $result = array_intersect_key($job, array_flip($fields));

//             if (isset($result['recruiter']) && is_array($result['recruiter'])) {
//                 $result['recruiter'] = array_filter(
//                     $result['recruiter'],
//                     fn ($value, $key) => in_array($key, ['id', 'name', 'first_name', 'last_name', 'profile_image'], true) || is_bool($value),
//                     ARRAY_FILTER_USE_BOTH
//                 );
//             }

//             if (isset($result['approved_by']) && is_array($result['approved_by'])) {
//                 $result['approved_by'] = array_filter(
//                     $result['approved_by'],
//                     fn ($value, $key) => in_array($key, ['id', 'name', 'first_name', 'last_name', 'profile_image', 'designation'], true) || is_bool($value),
//                     ARRAY_FILTER_USE_BOTH
//                 );
//             }

//             if (isset($result['pipeline_details']) && is_array($result['pipeline_details'])) {
//                 $result['pipeline_details'] = array_filter(
//                     $result['pipeline_details'],
//                     fn ($value, $key) => in_array($key, ['mapping_id', 'pipeline_id', 'pipeline_name'], true) || is_bool($value),
//                     ARRAY_FILTER_USE_BOTH
//                 );
//             }

//             return $result;
//         })->values()->toArray();

//             // Workassist-only summary visibility.
//             data_forget($responseData, 'data.summary.overall_ats_posted_jobs');
//             data_forget($responseData, 'data.summary.status_counts');
//             unset($masterData['departments']);
//             if (! $isSuperAdmin) {
//                 data_forget($responseData, 'data.summary.overall_workassist_jobs');
//             }

//             data_set($responseData, 'data.jobs.data', $mappedJobs);
//             data_set($responseData, 'data.master_data', $masterData);
//             data_forget($responseData, 'data.filters');
//             return response()->json($responseData, 200);
//         } elseif ($jobSource === 'ats_all') {
//         $user = $request->user();
//         // Super admins see every job. Normal users see their own ATS jobs,
//         // organization jobs visible to all, and jobs tagged for permissions.
//         $isSuperAdmin = $user->hasRole('super-admin');
//         $visibleUserIds = $isSuperAdmin
//             ? User::where('organization_id', $user->organization_id)->pluck('id')->all()
//             : [(int) $user->id];

//         $allowedAtsJobIds = $isSuperAdmin
//             ? null
//             : JobBasicDetail::query()
//                 ->where(function ($query) use ($user) {
//                     $query->where('recruiter_id', $user->id)
//                         ->orWhere(function ($visibleToAll) use ($user) {
//                             $visibleToAll->whereIn('recruiter_id', User::query()
//                                 ->where('organization_id', 1)
//                                 ->select('id'))
//                                 ->whereHas('companyDetail', function ($company) {
//                                     $company->where('visibility_type', 'all');
//                                 });
//                         })
//                         ->orWhereHas('visibilityUsers', function ($visibility) use ($user) {
//                             $visibility->where('users.id', $user->id);
//                         })
//                         ->orWhereHas('internalRecruiterResponsibilities', function ($responsibility) use ($user) {
//                             $responsibility->where('user_id', $user->id)
//                                 ->where(function ($permissions) {
//                                     $permissions->where('sourcing', 1)
//                                         ->orWhere('job_approval', 1)
//                                         ->orWhere('cv_approval', 1);
//                                 });
//                         });
//                 })
//                 ->pluck('id')
//                 ->map(fn ($id) => (int) $id)
//                 ->unique()
//                 ->values()
//                 ->toArray();

//         // Resolve permissions by ATS job owner, never by the publisher account.
//         $accessibleOwnerIds = $isSuperAdmin
//             ? User::query()->pluck('id')->all()
//             : JobBasicDetail::query()->whereIn('id', $allowedAtsJobIds)
//                 ->pluck('recruiter_id')->push($user->id)->unique()->all();
//         $visibleUserIds = $accessibleOwnerIds;
//         $showOtherRecruitersSharedJobs = ! $isSuperAdmin;

//         $statusId = $request->filled('status_id')
//             ? (int) $request->status_id
//             : null;

//         $sortBy = $request->filled('sort_by')
//             ? $request->sort_by
//             : 'new_to_old';

//         $page = max((int) $request->get('page', 1), 1);
//         $perPage = max((int) $request->get('per_page', 10), 1);

//         $selectedDepartmentIds = collect($request->input('department_ids', []))
//             ->when($request->filled('department_id'), function ($collection) use ($request) {
//                 return $collection->push($request->department_id);
//             })
//             ->filter()
//             ->map(fn ($id) => (int) $id)
//             ->unique()
//             ->values();

//         $departmentUserIds = $visibleUserIds;

//         if ($selectedDepartmentIds->isNotEmpty()) {
//             $departmentUserIds = User::whereIn('id', $visibleUserIds)
//                 ->whereHas('departments', function ($q) use ($selectedDepartmentIds) {
//                     $q->whereIn('departments.id', $selectedDepartmentIds->toArray());
//                 })
//                 ->pluck('id')
//                 ->toArray();

//             if (empty($departmentUserIds)) {
//                 $departmentUserIds = [-1];
//             }
//         }

//         // Recruiter and department filters intersect the authorized ATS jobs.
//         $listingPermissionQuery = JobBasicDetail::query()
//             ->when(! $isSuperAdmin, fn ($q) => $q->whereIn('id', $allowedAtsJobIds));
//         if ($selectedDepartmentIds->isNotEmpty()) {
//             $listingPermissionQuery->whereIn('recruiter_id', $departmentUserIds);
//         }
//         if ($request->filled('recruiter_id')) {
//             $selectedAtsOwnerIds = AtsUserRecruiterMapping::query()
//                 ->where('external_platform', 'workassist')
//                 ->where('is_active', true)
//                 ->where('external_recruiter_id', (int) $request->recruiter_id)
//                 ->pluck('ats_user_id')->unique()->all();
//             $listingPermissionQuery->whereIn('recruiter_id', $selectedAtsOwnerIds);
//         }
//         $listingAtsJobIds = (clone $listingPermissionQuery)->pluck('id')->map(fn ($id) => (int) $id)->all();
//         $workassistJobsForSync = collect();

//         $mappedJobsForSync = $this->atsWorkassistJobMappingQuery()
//             ->when(! $isSuperAdmin, function ($query) use ($allowedAtsJobIds) {
//                 $query->whereIn('ats_job_id', ! empty($allowedAtsJobIds) ? $allowedAtsJobIds : [-1]);
//             })
//             ->where('sync_status', 'published')
//             ->where('external_job_id', '>', 0)
//             ->get();

//         $verifiedMappingIds = $mappedJobsForSync->pluck('id')->all();
//         if ($mappedJobsForSync->isNotEmpty()) {
//             try {
//                 $statusResponse = Http::withHeaders([
//                     'authkey' => env('WORKASSIST_ATS_AUTH_KEY', 'yPehu2u7yBe9eguuyAeAugeHaQynuRuyuvyp'),
//                     'Accept' => 'application/json',
              
//                 ])->post(rtrim(env('WORKASSIST_API_URL'), '/') . '/api/v1/ats/job-status-details', [
//                     'external_job_ids' => $mappedJobsForSync->pluck('external_job_id')->values()->toArray(),
//                 ]);

//                 if (! $statusResponse->successful() || ! is_array(data_get($statusResponse->json(), 'data.jobs'))) {
//                     throw new \RuntimeException('Unable to verify Workassist job source.');
//                 }
//                 if ($statusResponse->successful()) {
//                     $workassistJobs = collect(data_get($statusResponse->json(), 'data.jobs', []));

//                     $missingFlagCount = $workassistJobs->filter(fn ($job) => ! is_array($job) || ! array_key_exists('is_ats_posted', $job))->count();
//                     if ($missingFlagCount > 0) {
//                         Log::warning('ATS job list: Workassist status response missing is_ats_posted.', [
//                             'missing_flag_count' => $missingFlagCount,
//                         ]);
//                     }
//                     $workassistJobsForSync = $workassistJobs->filter(fn ($job) => is_array($job) && in_array($job['is_ats_posted'] ?? null, [1, '1', true], true))->values();

//                     foreach ($mappedJobsForSync as $mapping) {
//                         $workassistJob = $workassistJobsForSync->firstWhere('external_job_id', $mapping->external_job_id);

//                         if (! $workassistJob) {
//                             continue;
//                         }

//                         JobBasicDetail::where('id', $mapping->ats_job_id)
//                             ->update([
//                                 'status_id' => $workassistJob['status_id'],
//                                 'admin_status_id' => $workassistJob['admin_status_id'] ?? $workassistJob['status_id'],
//                                 'is_published' => $workassistJob['is_published'] ?? null,
//                             ]);
//                     }
//                 }
//             } catch (Exception $e) {
//                 Log::error('ATS job list status sync error: ' . $e->getMessage());
//             }
//         }

//         // Published mappings determine source; the WA flag is required only for status synchronization.
//         $verifiedMappingQuery = fn () => $this->atsWorkassistJobMappingQuery()->whereIn('id', $verifiedMappingIds);

//         $atsMappedExternalJobIds = $verifiedMappingQuery()
//             ->whereIn('ats_job_id', $listingAtsJobIds)
//             ->where('sync_status', 'published')->whereNotNull('external_job_id')
//             ->pluck('external_job_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
//         // Exact authorized external job IDs are the sole WA listing scope.
//         $externalRecruiterIds = [-1];
//         $sharedExternalIds = $atsMappedExternalJobIds;

//         $jobSource = $atsSourceFilter;
//         if (! in_array($jobSource, ['ats_jobs_only', 'ats_posted_workassist_job'], true)) {
//             $jobSource = 'all';
//         }

//         $externalJobIdsFilter = null;
//         $excludeExternalJobIdsFilter = null;

//         if (in_array($jobSource, ['all', 'ats_posted_workassist_job'], true)) {
//             $externalJobIdsFilter = ! empty($atsMappedExternalJobIds) ? $atsMappedExternalJobIds : [-1];
//         }

//         if ($jobSource === 'workassist_job') {
//             $excludeExternalJobIdsFilter = ! empty($atsMappedExternalJobIds) ? $atsMappedExternalJobIds : null;
//         }

//         if ($jobSource === 'ats_jobs_only') {
//             $externalJobIdsFilter = [-1];
//         }

//         // Include ATS-posted Workassist jobs whose ATS company matches company_search.
//         // This is independent of the Workassist recruiter's own company name.
//         $companyMatchedExternalJobIds = [];
//         if ($request->filled('company_search')) {
//             $companySearchForMapping = trim((string) $request->company_search);
//             $companyMatchedAtsJobIds = JobBasicDetail::query()
//                 ->when(! $isSuperAdmin, function ($query) use ($allowedAtsJobIds) {
//                     $query->whereIn('id', ! empty($allowedAtsJobIds) ? $allowedAtsJobIds : [-1]);
//                 })
//                 ->whereHas('companyDetail.company', function ($query) use ($companySearchForMapping) {
//                     $query->where('company_name', 'like', '%' . $companySearchForMapping . '%');
//                 })
//                 ->pluck('id');

//             if ($companyMatchedAtsJobIds->isNotEmpty()) {
//                 $companyMatchedExternalJobIds = $verifiedMappingQuery()
//                     ->whereIn('ats_job_id', $companyMatchedAtsJobIds->all())
//                     ->whereIn('ats_job_id', $listingAtsJobIds)
//                     ->where('sync_status', 'published')
//                     ->whereNotNull('external_job_id')
//                     ->pluck('external_job_id')
//                     ->map(fn ($id) => (int) $id)
//                     ->unique()
//                     ->values()
//                     ->toArray();
//             }
//         }

//         // Visibility-all and permission-tagged jobs are both accessible.
//         $sharedOnlyView = false;

//         $workassistPayload = [
//             'ats_source_scope' => true,
//             'external_recruiter_ids' => $externalRecruiterIds,
//             'shared_external_job_ids' => $jobSource === 'ats_jobs_only' || $jobSource === 'workassist_job' ? [] : $sharedExternalIds,
//             'summary_login_external_recruiter_ids' => AtsUserRecruiterMapping::where('ats_user_id', $user->id)
//                 ->where('external_platform', 'workassist')
//                 ->where('is_active', true)
//                 ->pluck('external_recruiter_id')->filter()->values()->toArray(),
//             'external_job_ids' => $externalJobIdsFilter,
//             'exclude_external_job_ids' => $excludeExternalJobIdsFilter,

//             'search' => $request->search,
//             'job_title' => $request->job_title,
//             'industry_id' => $request->industry_id,
//             'specialization_id' => $request->specialization_id,
//             'company_search' => $request->company_search,
//             'company_matched_external_job_ids' => $companyMatchedExternalJobIds,
//             'job_type' => $request->job_type,
//             'job_type_id' => $request->job_type_id,
//             'status_id' => $statusId,
//             'status_name' => $request->status_name,
//             'recruiter_id' => null, // ATS owner filter already applied to mapped IDs.
//             'location' => $request->location,
//             'from_date' => $request->from_date,
//             'to_date' => $request->to_date,
//             'sort_by' => $sortBy,
//             'per_page' => max(1, count($atsMappedExternalJobIds)),
//             'page' => 1,
//         ];

//         $response = Http::connectTimeout(5)
//             ->timeout(15)
//             ->timeout(60)
//             ->retry(2, 1000)
//             ->withHeaders([
//                 'authkey' => env('WORKASSIST_ATS_AUTH_KEY', 'yPehu2u7yBe9eguuyAeAugeHaQynuRuyuvyp'),
//                 'Accept' => 'application/json',
//             ])
//             ->post(
//                 rtrim(env('WORKASSIST_API_URL'), '/') . '/api/v1/ats/recruiter/jobs',
//                 $workassistPayload
//             );

//         if (! $response->successful()) {
//             throw new Exception('Unable to fetch jobs from Workassist.');
//         }

//         $responseData = $response->json();

//         $masterData = data_get($responseData, 'data.master_data', []);
//         if (! $isSuperAdmin) {
//             $masterData['other_recruiters_visibility_all'] = [
//                 ['value' => 1, 'label' => 'Yes'],
//                 ['value' => 0, 'label' => 'No'],
//             ];
//         } else {
//             unset($masterData['other_recruiters_visibility_all']);
//         }

//         // Masters use the complete authorized ATS scope, not listing filters or page.
//         $masterPublishedIds = $verifiedMappingQuery()
//             ->where('sync_status', 'published')->whereNotNull('external_job_id')
//             ->select('ats_job_id');
//         $masterJobsQuery = JobBasicDetail::query()
//             ->when(! $isSuperAdmin, fn ($q) => $q->whereIn('id', $allowedAtsJobIds));
//         if ($jobSource === 'ats_jobs_only') {
//             $masterJobsQuery->whereNotIn('id', clone $masterPublishedIds);
//         } elseif ($jobSource === 'ats_posted_workassist_job') {
//             $masterJobsQuery->whereIn('id', clone $masterPublishedIds);
//         }
//         $masterJobs = $masterJobsQuery->with([
//             'status:id,name', 'industry:id,name',
//             'jobLocation:id,state_id,city_name', 'jobLocation.state:id,state_name',
//             'primaryResponsibilityDetail.jobType:id,name',
//             'companyDetail.company:id,company_name',
//         ])->get();
//         $masterOptions = function ($items) {
//             return collect($items)->filter(fn ($item) => data_get($item, 'id') !== null && filled(data_get($item, 'name')))
//                 ->map(fn ($item) => ['id' => data_get($item, 'id'), 'name' => data_get($item, 'name')])
//                 ->unique('id')->sortBy('name')->values()->all();
//         };
//         $masterData['statuses'] = $masterOptions($masterJobs->pluck('status'));
//         $masterData['industries'] = $masterOptions($masterJobs->pluck('industry'));
//         $masterData['locations'] = $masterOptions($masterJobs->flatMap(fn ($job) => $job->jobLocation)
//             ->map(fn ($location) => ['id' => $location->id, 'name' => $location->state?->state_name
//                 ? $location->city_name . '-' . $location->state->state_name : $location->city_name]));
//         $masterData['job_types'] = $masterOptions($masterJobs->flatMap(function ($job) {
//             $types = $job->primaryResponsibilityDetail?->jobType;
//             return $types instanceof \Illuminate\Support\Collection ? $types : ($types ? [$types] : []);
//         }));
//         $companyMaster = $masterJobs->map(fn ($job) => data_get($job, 'companyDetail.company.company_name'))
//             ->filter()->unique(fn ($name) => mb_strtolower(trim((string) $name)))->values();
//         $masterOwnerIds = $masterJobs->pluck('recruiter_id')->filter()->unique()->all();
//         if ($request->filled('location_search')) {
//             $locationSearch = trim((string) $request->location_search);
//             $masterData['locations'] = collect($masterData['locations'])
//                 ->filter(fn ($location) => stripos($location['name'], $locationSearch) !== false)->values()->all();
//         }

//         $atsUsers = User::with(['departments:id,name', 'workassistRecruiterMapping'])
//             ->whereIn('id', $isSuperAdmin ? $visibleUserIds : JobBasicDetail::query()
//                 ->whereIn('id', $allowedAtsJobIds)
//                 ->pluck('recruiter_id')->push($user->id)->unique()->all())
//             ->get();

//         $userDepartmentsByUserId = $atsUsers->mapWithKeys(function ($u) {
//             return [
//                 $u->id => $u->departments->map(function ($department) {
//                     return [
//                         'id' => $department->id,
//                         'name' => $department->name,
//                     ];
//                 })->values()->toArray()
//             ];
//         });

//         $userDataByUserId = $atsUsers->mapWithKeys(function ($u) {
//             return [
//                 $u->id => [
//                     'id' => $u->id,
//                     'name' => trim(($u->first_name ?? '') . ' ' . ($u->last_name ?? '')),
//                     'email' => $u->email,
//                     'mobile_number' => $u->mobile_number,
//                 ]
//             ];
//         });

//         $workassistRecruiterMappings = AtsUserRecruiterMapping::whereIn('ats_user_id', $isSuperAdmin
//                 ? $visibleUserIds
//                 : $accessibleOwnerIds)
//             ->where('external_platform', 'workassist')
//             ->where('is_active', true)
//             ->whereNotNull('external_recruiter_id')
//             ->get();

//         $atsUserIdByExternalRecruiterId = $workassistRecruiterMappings
//             ->pluck('ats_user_id', 'external_recruiter_id');

//         $workassistRecruiterMappingByExternalRecruiterId = $workassistRecruiterMappings
//             ->keyBy('external_recruiter_id');

//         // Organization-wide unique recruiter master, independent of page/jobs.
//         $allMappingsForMaster = AtsUserRecruiterMapping::query()
//             ->whereIn('ats_user_id', $masterOwnerIds)
//             ->where('external_platform', 'workassist')
//             ->where('is_active', true)
//             ->whereNotNull('external_recruiter_id')
//             ->get(['ats_user_id', 'external_recruiter_id']);
//         $recruiterUsersForMaster = User::query()
//             ->whereIn('id', $allMappingsForMaster->pluck('ats_user_id')->all())
//             ->get(['id', 'first_name', 'last_name'])->keyBy('id');
//         $masterData['recruiters'] = $allMappingsForMaster
//             ->unique('external_recruiter_id')
//             ->map(function ($mapping) use ($recruiterUsersForMaster) {
//                 $recruiter = $recruiterUsersForMaster->get((int) $mapping->ats_user_id);
//                 return [
//                     'id' => (int) $mapping->external_recruiter_id,
//                     'name' => $recruiter
//                         ? trim(($recruiter->first_name ?? '') . ' ' . ($recruiter->last_name ?? ''))
//                         : 'Recruiter #' . $mapping->external_recruiter_id,
//                 ];
//             })->sortBy('name')->values()->all();

//         $masterData['job_source'] = [
//             ['id' => 'ats_all', 'name' => 'All Jobs'],
//             ['id' => 'ats_jobs_only', 'name' => 'ATS Jobs Only'],
//             ['id' => 'ats_posted_workassist_job', 'name' => 'ATS Posted Workassist Jobs'],
//         ];

//         $masterData['departments'] = $atsUsers->whereIn('id', $masterOwnerIds)
//             ->flatMap(function ($u) {
//                 return $u->departments;
//             })
//             ->filter()
//             ->unique('id')
//             ->map(function ($department) {
//                 return [
//                     'id' => $department->id,
//                     'name' => $department->name,
//                 ];
//             })
//             ->values()
//             ->toArray();

//         // Use the already-fetched Workassist status response as an approver image fallback.
//         $approvedByFromStatus = $workassistJobsForSync
//             ->filter(fn ($row) => is_array($row) && ! empty($row['external_job_id']))
//             ->keyBy(fn ($row) => (int) $row['external_job_id']);

//         $jobs = data_get($responseData, 'data.jobs.data', []);

//         $externalJobIds = collect($jobs)
//             ->map(function ($job) {
//                 return $this->getWorkassistJobIdFromApiJob($job);
//             })
//             ->filter()
//             ->map(fn ($id) => (int) $id)
//             ->unique()
//             ->values()
//             ->toArray();

//         $mappingsByExternalJobId = $verifiedMappingQuery()->whereIn('external_job_id', $externalJobIds)->whereIn('ats_job_id', $listingAtsJobIds)->get()->keyBy('external_job_id')
//             ->filter(function ($mapping) {
//                 return $mapping
//                     && ! empty($mapping->ats_job_id)
//                     && ! empty($mapping->external_job_id)
//                     && $mapping->sync_status === 'published';
//             });

//         // Resolve approvers once per page using Workassist recruiter mappings and ATS roles.
//         $workassistApprovers = collect($jobs)
//             ->pluck('approved_by')
//             ->filter(fn ($approver) => is_array($approver) && ! empty($approver['id']))
//             ->values();

//         $approverExternalIds = $workassistApprovers->pluck('id')->map(fn ($id) => (int) $id)->unique()->all();
//         $approverEmails = $workassistApprovers->pluck('email')->filter()->unique()->all();

//         $approverMappings = AtsUserRecruiterMapping::where('external_platform', 'workassist')
//             ->whereIn('external_recruiter_id', $approverExternalIds)
//             ->get()
//             ->keyBy('external_recruiter_id');

//         $approverAtsIds = $approverMappings->pluck('ats_user_id')->filter()->all();
//         $approverAtsUsers = User::with('roles')
//             ->where('organization_id', 1)
//             ->where(function ($query) use ($approverAtsIds, $approverEmails) {
//                 $query->whereIn('id', $approverAtsIds)
//                     ->orWhereIn('email', $approverEmails);
//             })
//             ->get();

//         $approverUsersById = $approverAtsUsers->keyBy('id');
//         $approverUsersByEmail = $approverAtsUsers->keyBy(fn ($atsUser) => strtolower((string) $atsUser->email));

//         $loginUserId = $user->id;

//         $mappedJobs = collect($jobs)->map(function ($job) use (
//             $mappingsByExternalJobId,
//             $loginUserId,
//             $userDepartmentsByUserId,
//             $userDataByUserId,
//             $atsUserIdByExternalRecruiterId,
//             $workassistRecruiterMappingByExternalRecruiterId,
//             $isSuperAdmin,
//             $approverMappings,
//             $approverUsersById,
//             $approverUsersByEmail,
//             $approvedByFromStatus
//         ) {
//             $externalJobId = $this->getWorkassistJobIdFromApiJob($job);

//             $mapping = $externalJobId
//                 ? ($mappingsByExternalJobId[(int) $externalJobId] ?? null)
//                 : null;

//             $isAtsPostedJob = $mapping ? true : false;
//             $isWorkassistOnlyJob = ! $isAtsPostedJob;

//             $createdByAtsUserId = $mapping ? (int) $mapping->published_by : null;

//             $isCreatedByLoginUser = $isAtsPostedJob && $createdByAtsUserId === (int) $loginUserId;

//             $job['id'] = $mapping ? (int) $mapping->ats_job_id : $externalJobId;
//             $job['workassist_job_id'] = $externalJobId;
//             $job['ats_job_id'] = $mapping ? (int) $mapping->ats_job_id : null;

//             $job['job_source'] = $isAtsPostedJob ? 'ats_posted_workassist_job' : 'workassist_job';
//             $job['is_workassist_job'] = $isWorkassistOnlyJob;
//             $job['is_ats_posted_job'] = $isAtsPostedJob;
//             $job['is_ats_job_only'] = false;

//             $job['approved_by'] = $job['approved_by'] ?? null;
//             $statusApprover = $externalJobId
//                 ? data_get($approvedByFromStatus->get((int) $externalJobId), 'approved_by')
//                 : null;
//             if (is_array($statusApprover) && ! empty($statusApprover['profile_image'])) {
//                 if (! is_array($job['approved_by'])) {
//                     $job['approved_by'] = $statusApprover;
//                 } elseif ((int) ($job['approved_by']['id'] ?? 0) === (int) ($statusApprover['id'] ?? 0)) {
//                     $job['approved_by']['profile_image'] = $job['approved_by']['profile_image']
//                         ?? $statusApprover['profile_image'];
//                 }
//             }
//             if (is_array($job['approved_by'])) {
//                 $approver = $job['approved_by'];
//                 $externalApproverId = (int) ($approver['id'] ?? 0);
//                 $mappedApprover = $approverMappings->get($externalApproverId);
//                 $atsApprover = $mappedApprover
//                     ? $approverUsersById->get((int) $mappedApprover->ats_user_id)
//                     : null;
//                 if (! $atsApprover && ! empty($approver['email'])) {
//                     $atsApprover = $approverUsersByEmail->get(strtolower((string) $approver['email']));
//                 }
//                 $approverRoles = $atsApprover ? $atsApprover->getRoleNames()->values()->all() : [];
//                 $job['approved_by']['profile_image'] = $approver['profile_image'] ?? null;
//                 $job['approved_by']['designation'] = $approverRoles;
//             }

//             $job['status_change_allowed'] = $isCreatedByLoginUser;
//             $job['edit_allowed'] = $isCreatedByLoginUser || $isSuperAdmin;

//             $publishedByUserId = $mapping ? (int) $mapping->published_by : null;

//             $atsOwnerUserId = $publishedByUserId;

//             if (! $atsOwnerUserId && ! empty($job['recruiter']['id'])) {
//                 $atsOwnerUserId = $atsUserIdByExternalRecruiterId[$job['recruiter']['id']] ?? null;
//             }

//             if (! $atsOwnerUserId && ! empty($job['recruiter_id'])) {
//                 $atsOwnerUserId = $atsUserIdByExternalRecruiterId[$job['recruiter_id']] ?? null;
//             }

//             $job['ats_user'] = $atsOwnerUserId
//                 ? ($userDataByUserId[$atsOwnerUserId] ?? null)
//                 : null;

//             $job['departments'] = $atsOwnerUserId
//                 ? ($userDepartmentsByUserId[$atsOwnerUserId] ?? [])
//                 : [];

//             $recruiterMapping = null;

//             if (! empty($job['recruiter']['id'])) {
//                 $recruiterMapping = $workassistRecruiterMappingByExternalRecruiterId[$job['recruiter']['id']] ?? null;
//             }

//             if (! $recruiterMapping && ! empty($job['recruiter_id'])) {
//                 $recruiterMapping = $workassistRecruiterMappingByExternalRecruiterId[$job['recruiter_id']] ?? null;
//             }

//             $job['workassist_mapping'] = $mapping ? [
//                 'ats_job_id' => (int) $mapping->ats_job_id,
//                 'external_job_id' => (int) $mapping->external_job_id,
//                 'external_platform' => $mapping->external_platform,
//                 'published_by' => $mapping->published_by,
//                 'external_recruiter_id' => $mapping->external_recruiter_id,
//                 'sync_status' => $mapping->sync_status,
//                 'sync_error' => $mapping->sync_error,
//                 'published_at' => $mapping->published_at,
//             ] : ($recruiterMapping ? [
//                 'ats_user_id' => $recruiterMapping->ats_user_id,
//                 'external_recruiter_id' => $recruiterMapping->external_recruiter_id,
//                 'external_platform' => $recruiterMapping->external_platform,
//                 'external_email' => $recruiterMapping->external_email,
//                 'external_mobile' => $recruiterMapping->external_mobile,
//                 'is_active' => $recruiterMapping->is_active,
//             ] : null);

//             return $job;
//         })->values()->toArray();

//         $authorizedExternalLookup = array_fill_keys($atsMappedExternalJobIds, true);
//         $mappedJobs = collect($mappedJobs)->filter(function ($job) use ($authorizedExternalLookup) {
//             return ($job['job_source'] ?? null) === 'ats_posted_workassist_job'
//                 && isset($authorizedExternalLookup[(int) ($job['workassist_job_id'] ?? 0)]);
//         })->values()->all();

//         $atsJobs = [];
//         $atsOnlyFilteredTotal = 0;

//         $atsApprovedByUserIds = JobBasicDetail::query()
//             ->whereNotNull('status_changed_by_id')
//             ->pluck('status_changed_by_id')
//             ->filter()
//             ->map(fn ($id) => (int) $id)
//             ->unique()
//             ->values()
//             ->toArray();

//         $atsApprovedByUsers = User::query()
//             ->select('id', 'first_name', 'last_name', 'email', 'mobile_number', 'status', 'avatar')
//             ->with('roles')
//             ->whereIn('id', $atsApprovedByUserIds)
//             ->get()
//             ->keyBy('id');

//         if ($jobSource !== 'workassist_job') {
//             $atsMappingsByJobId = $verifiedMappingQuery()
//                 ->when(! $isSuperAdmin, function ($query) use ($allowedAtsJobIds) {
//                     $query->whereIn('ats_job_id', ! empty($allowedAtsJobIds) ? $allowedAtsJobIds : [-1]);
//                 })
//                 ->where('sync_status', 'published')
//                 ->whereNotNull('external_job_id')
//                 ->get()
//                 ->keyBy(function ($mapping) {
//                     return (int) $mapping->ats_job_id;
//                 });

//             $mappedAtsJobIds = $atsMappingsByJobId
//                 ->keys()
//                 ->map(fn ($id) => (int) $id)
//                 ->values()
//                 ->toArray();

//             // Personal and overall cards remain independent; status cards respect the recruiter filter.
//             // Classify each ATS job once using its published Workassist mapping.
//             $publishedAtsIds = $verifiedMappingQuery()
//                 ->where('sync_status', 'published')
//                 ->whereNotNull('external_job_id')
//                 ->whereNotNull('ats_job_id')
//                 ->select('ats_job_id');

//             $ownJobsQuery = JobBasicDetail::query()
//                 ->where('recruiter_id', $user->id);

//             $ownAtsOnlyJobs = (int) (clone $ownJobsQuery)
//                 ->whereNotIn('id', clone $publishedAtsIds)->count();
//             $ownAtsPostedJobs = (int) (clone $ownJobsQuery)
//                 ->whereIn('id', clone $publishedAtsIds)->count();

//             $ownStatusQuery = $request->filled('recruiter_id')
//                 ? JobBasicDetail::query()->whereIn('id', $listingAtsJobIds)
//                 : clone $ownJobsQuery;
//             if ($jobSource === 'ats_jobs_only') {
//                 $ownStatusQuery->whereNotIn('id', clone $publishedAtsIds);
//             } elseif ($jobSource === 'ats_posted_workassist_job') {
//                 $ownStatusQuery->whereIn('id', clone $publishedAtsIds);
//             }

//             $ownStatusCounts = (clone $ownStatusQuery)
//                 ->select('status_id', DB::raw('COUNT(*) as count'))
//                 ->groupBy('status_id')->pluck('count', 'status_id');

//             // Count other owners' jobs only when visible to all or permission-tagged.
//             // For normal users reuse the existing listing permission scope.
//             $sharedSummaryQuery = JobBasicDetail::query()
//                 ->where('recruiter_id', '!=', $user->id);
//             if (! $isSuperAdmin) {
//                 $sharedSummaryQuery->whereIn('id', $allowedAtsJobIds);
//             } else {
//                 $sharedSummaryQuery->where(function ($query) use ($user) {
//                     $query->where(function ($visibleToAll) use ($user) {
//                         $visibleToAll->whereIn('recruiter_id', User::query()
//                             ->where('organization_id', 1)->select('id'))
//                             ->whereHas('companyDetail', function ($company) {
//                                 $company->where('visibility_type', 'all');
//                             });
//                     })->orWhereHas('visibilityUsers', function ($visibility) use ($user) {
//                             $visibility->where('users.id', $user->id);
//                         })
//                         ->orWhereHas('internalRecruiterResponsibilities', function ($responsibility) use ($user) {
//                         $responsibility->where('user_id', $user->id)
//                             ->where(function ($permissions) {
//                                 $permissions->where('sourcing', 1)
//                                     ->orWhere('job_approval', 1)
//                                     ->orWhere('cv_approval', 1);
//                             });
//                     });
//                 });
//             }

//             $combinedSummary = [
//                 'total_jobs' => (int) $ownStatusQuery->count(),
//                 'active_jobs' => (int) ($ownStatusCounts[26] ?? 0),
//                 'under_review_jobs' => (int) ($ownStatusCounts[25] ?? 0),
//                 'inactive_jobs' => (int) ($ownStatusCounts[29] ?? 0),
//                 'expired_jobs' => (int) ($ownStatusCounts[30] ?? 0),
//                 'draft_jobs' => (int) ($ownStatusCounts[24] ?? 0),
//                 'rejected_jobs' => (int) ($ownStatusCounts[28] ?? 0),
//                 'my_draft_jobs' => (int) (clone $ownJobsQuery)->where('status_id', 24)->count(),
//                 'my_ats_jobs_only' => $ownAtsOnlyJobs,
//                 'my_ats_posted_workassist_jobs' => $ownAtsPostedJobs,
//                 'other_recruiters_visibility_all_jobs' => (int) $sharedSummaryQuery->count(),
//             ];

//             if ($isSuperAdmin) {
//                 $combinedSummary['overall_ats_jobs'] = (int) JobBasicDetail::query()->count();
//                 $combinedSummary['overall_ats_posted_workassist_jobs'] = (int) JobBasicDetail::query()
//                     ->whereIn('id', clone $publishedAtsIds)->count();
//             }

//             data_set($responseData, 'data.summary', $combinedSummary);

//             $atsJobsQuery = JobBasicDetail::query()
//                 ->whereIn('id', $listingAtsJobIds);

//             if ($jobSource === 'ats_jobs_only') {
//                 $atsJobsQuery->whereNotIn('id', $mappedAtsJobIds);
//             } elseif ($jobSource === 'ats_posted_workassist_job') {
//                 $atsJobsQuery->whereIn('id', ! empty($mappedAtsJobIds) ? $mappedAtsJobIds : [-1]);
//             }

//             if ($request->filled('company_search')) {
//                 $companySearch = trim((string) $request->company_search);
//                 $atsJobsQuery->whereHas('companyDetail.company', function ($query) use ($companySearch) {
//                     $query->where('company_name', 'like', '%' . $companySearch . '%');
//                 });
//             }

//             if ($statusId !== null) {
//                 $atsJobsQuery->where('status_id', $statusId);
//             }

//             if ($request->filled('status_name')) {
//                 $atsJobsQuery->whereHas('status', fn ($q) => $q->where('name', $request->status_name));
//             }

//             if ($request->filled('search')) {
//                 $search = $request->search;

//                 if (ctype_digit(trim((string) $search))) {
//                     $atsJobsQuery->where('id', (int) $search);
//                 } else {
//                 $atsJobsQuery->where(function ($q) use ($search) {
//                     $q->where('job_title', 'like', "%{$search}%")
//                         ->orWhere('id', $search)
//                         ->orWhereHas('jobLocation', function ($location) use ($search) {
//                             $location->where('city_name', 'like', "%{$search}%");
//                         })
//                         ->orWhereHas('primaryResponsibilityDetail.jobType', function ($type) use ($search) {
//                             $type->where('name', 'like', "%{$search}%");
//                         });
//                 });
//                 }
//             }

//             if ($request->filled('job_title')) {
//                 $atsJobsQuery->where('job_title', 'like', '%' . $request->job_title . '%');
//             }

//             if ($request->filled('industry_id')) {
//                 $atsJobsQuery->where('industry_id', $request->industry_id);
//             }
//             if ($request->filled('specialization_id')) {
//                 $atsJobsQuery->where('specialization_id', $request->specialization_id);
//             }

//             if ($request->filled('location')) {
//                 $atsJobsQuery->whereHas('jobLocation', function ($q) use ($request) {
//                     $location = trim((string) $request->location);
//                     $q->where(function ($city) use ($location) {
//                         $city->where('city_name', 'like', '%' . $location . '%');
//                         if (str_contains($location, '-')) {
//                             [$cityName, $stateName] = array_map('trim', explode('-', $location, 2));
//                             $city->orWhere(function ($cityState) use ($cityName, $stateName) {
//                                 $cityState->where('city_name', $cityName)
//                                     ->whereHas('state', fn ($state) => $state->where('state_name', $stateName));
//                             });
//                         }
//                     });
//                 });
//             }

//             if ($request->filled('job_type')) {
//                 $atsJobsQuery->whereHas('primaryResponsibilityDetail.jobType', function ($q) use ($request) {
//                     $q->where('name', $request->job_type);
//                 });
//             }

//             if ($request->filled('job_type_id')) {
//                 $atsJobsQuery->whereHas('primaryResponsibilityDetail.jobType', function ($q) use ($request) {
//                     $q->where('id', $request->job_type_id);
//                 });
//             }



//             if ($request->filled('from_date')) {
//                 $atsJobsQuery->where('job_post_date', '>=', $request->from_date . ' 00:00:00');
//             }

//             if ($request->filled('to_date')) {
//                 $atsJobsQuery->where('job_post_date', '<=', $request->to_date . ' 23:59:59');
//             }

//             if (in_array($jobSource, ['all', 'ats_jobs_only'], true)) {
//                 $atsOnlyFilteredCountQuery = clone $atsJobsQuery;

//                 if ($jobSource === 'all' && ! empty($mappedAtsJobIds)) {
//                     $atsOnlyFilteredCountQuery->whereNotIn('id', $mappedAtsJobIds);
//                 }

//                 $atsOnlyFilteredTotal = (int) $atsOnlyFilteredCountQuery->count();
//             }

//             switch ($sortBy) {
//                 case 'old_to_new':
//                     $atsJobsQuery->orderBy('job_post_date', 'asc');
//                     break;
//                 case 'a_to_z':
//                     $atsJobsQuery->orderBy('job_title', 'asc');
//                     break;
//                 case 'z_to_a':
//                     $atsJobsQuery->orderBy('job_title', 'desc');
//                     break;
//                 case 'new_to_old':
//                 default:
//                     $atsJobsQuery->orderByRaw('COALESCE(updated_at, created_at, job_post_date) DESC')
//                         ->orderBy('id', 'desc');
//                     break;
//             }

//             $atsJobs = $atsJobsQuery
//                 ->with([
//                     'atsRecruiter',
//                     'industry:id,name',
//                     'status:id,name',
//                     'jobLocation:id,state_id,city_name',
//                     'jobLocation.state:id,state_name',
//                     'primaryResponsibilityDetail.jobType:id,name',
//                     'specialization:id,name',
//                     'companyDetail:id,job_basic_detail_id,company_id,primary_hr_contact_id,external_hr_contact_id,visibility_type',
//                     'companyDetail.company:id,company_code,company_name,legal_name,industry,status',
//                     'companyDetail.primaryHr:id,company_id,full_name,work_email,designation,status,is_primary',
//                     'companyDetail.externalHr:id,company_id,full_name,work_email,designation,status,is_primary',
//                     'visibilityUsers:id,first_name,last_name,email,mobile_country_code,mobile_number,status',
//                     'internalRecruiterResponsibilities:id,job_basic_detail_id,user_id,job_approval,sourcing,cv_approval',
//                     'internalRecruiterResponsibilities.user:id,first_name,last_name,email,mobile_country_code,mobile_number,status',
//                 ])
//                 ->get()
//                 ->map(function ($job) use (
//                     $atsMappingsByJobId,
//                     $userDepartmentsByUserId,
//                     $userDataByUserId,
//                     $atsApprovedByUsers,
//                     $workassistJobsForSync,
//                     $approverMappings,
//                     $approverUsersById,
//                     $approverUsersByEmail,
//                     $user,
//                     $isSuperAdmin
//                 ) {
//                     $mapping = $atsMappingsByJobId[(int) $job->id] ?? null;
//                     $isAtsPostedJob = $mapping && $mapping->external_job_id;

//                     $owner = $job->atsRecruiter;
//                     $mappedRecruiter = $owner ? [
//                         'id' => $owner->id,
//                         'name' => trim(($owner->first_name ?? '') . ' ' . ($owner->last_name ?? '')),
//                         'profile_image' => $owner->avatar_url ?? null,
//                     ] : null;

//                     if ($isAtsPostedJob) {
//                         $publisherUser = $userDataByUserId[(int) $mapping->published_by] ?? null;
//                         $externalRecruiterId = $mapping->external_recruiter_id
//                             ? (int) $mapping->external_recruiter_id
//                             : null;

//                         $mappedRecruiter = [
//                             'id' => $externalRecruiterId,
//                             'name' => $mappedRecruiter['name']
//                                 ?? $publisherUser['name']
//                                 ?? ($externalRecruiterId ? 'Recruiter #' . $externalRecruiterId : null),
//                             'profile_image' => $mappedRecruiter['profile_image'] ?? null,
//                             'company_name' => null,
//                             'company_logo' => null,
//                         ];
//                     }

//                     $approvedBy = null;

//                     if (! $isAtsPostedJob && ! empty($job->status_changed_by_id)) {
//                         $approvedByUser = $atsApprovedByUsers->get((int) $job->status_changed_by_id);

//                         $approvedBy = $approvedByUser
//                             ? [
//                                 'id' => $approvedByUser->id,
//                                 'name' => trim(
//                                     ($approvedByUser->first_name ?? '') . ' ' .
//                                     ($approvedByUser->last_name ?? '')
//                                 ),
//                                 'email' => $approvedByUser->email ?? null,
//                                 'mobile_number' => $approvedByUser->mobile_number ?? null,
//                                 'status' => $approvedByUser->status ?? null,
//                                 'profile_image' => $approvedByUser->avatar_url ?? null,
//                                 'designation' => $approvedByUser->getRoleNames()->values()->all(),
//                             ]
//                             : null;
//                     }

//                     if ($isAtsPostedJob && $mapping && ! empty($mapping->external_job_id)) {
//                         $workassistStatusJob = $workassistJobsForSync->firstWhere(
//                             'external_job_id',
//                             (int) $mapping->external_job_id
//                         );

//                         if ($workassistStatusJob) {
//                             $approvedBy = $workassistStatusJob['approved_by'] ?? null;
//                             if (is_array($approvedBy)) {
//                                 $externalApproverId = (int) ($approvedBy['id'] ?? 0);
//                                 $mappedApprover = $approverMappings->get($externalApproverId);
//                                 $atsApprover = $mappedApprover
//                                     ? $approverUsersById->get((int) $mappedApprover->ats_user_id)
//                                     : null;
//                                 if (! $atsApprover && ! empty($approvedBy['email'])) {
//                                     $atsApprover = $approverUsersByEmail->get(strtolower((string) $approvedBy['email']));
//                                 }
//                                 $roles = $atsApprover ? $atsApprover->getRoleNames()->values()->all() : [];
//                                 $approvedBy['profile_image'] = $approvedBy['profile_image'] ?? null;
//                                 $approvedBy['designation'] = $roles;
//                             }
//                         }
//                     }

//                     return [
//                         'id' => $job->id,
//                         'workassist_job_id' => $isAtsPostedJob ? (int) $mapping->external_job_id : null,
//                         'ats_job_id' => $job->id,
//                         'job_source' => $isAtsPostedJob ? 'ats_posted_workassist_job' : 'ats_jobs_only',
//                         'is_workassist_job' => false,
//                         'is_ats_posted_job' => (bool) $isAtsPostedJob,
//                         'job_title' => $job->job_title,
//                         'slug' => $job->slug ?? null,
//                         'industry_id' => $job->industry_id ?? null,
//                         'specialization_id' => $job->specialization_id ?? null,
//                         'industry_name' => $job->industry?->name ?? null,
//                         'specialization_name' => $job->specialization?->name ?? null,
//                         'recruiter' => $mappedRecruiter,
//                         'job_type' => data_get($job, 'primaryResponsibilityDetail.jobType.name'),
//                         'locations' => $job->jobLocation->map(fn ($location) => $location->state?->state_name ? $location->city_name . '-' . $location->state->state_name : $location->city_name)->implode(', '),
//                         'experience' => null,
//                         'applications_count' => 0,
//                         'new_applications_count' => 0,
//                         'status_id' => $job->status_id,
//                         'status_name' => $job->status?->name,
//                         'approved_by' => $approvedBy,
//                         'change_status' => null,
//                         'created_on' => $job->created_at,
//                         'job_post_date' => $job->job_post_date ?? null,
//                         'updated_at' => $job->getRawOriginal('updated_at'),
//                         'publish_language' => $job->publish_language ?? null,
//                         'published_language_name' => null,
//                         'is_published' => $job->is_published ?? null,
//                         'view_count' => $job->view_count ?? 0,
//                         'is_ats_job_only' => ! $isAtsPostedJob,
//                         'status_change_allowed' => (int) $job->recruiter_id === (int) $user->id,
//                         'edit_allowed' => $isSuperAdmin || (int) $job->recruiter_id === (int) $user->id,
//                         'ats_user' => $userDataByUserId[$job->recruiter_id] ?? null,
//                         'departments' => $userDepartmentsByUserId[$job->recruiter_id] ?? [],
//                         'company_module' => $this->formatJobCompanyModule($job),
//                         'workassist_mapping' => $mapping ? [
//                             'ats_job_id' => (int) $mapping->ats_job_id,
//                             'external_job_id' => $mapping->external_job_id ? (int) $mapping->external_job_id : null,
//                             'external_platform' => $mapping->external_platform,
//                             'published_by' => $mapping->published_by,
//                             'external_recruiter_id' => $mapping->external_recruiter_id,
//                             'sync_status' => $mapping->sync_status,
//                             'sync_error' => $mapping->sync_error,
//                             'published_at' => $mapping->published_at,
//                         ] : null,
//                     ];
//                 })
//                 ->values()
//                 ->toArray();
//         }

//         $atsJobsByAtsId = collect($atsJobs)->keyBy(function ($job) {
//             return (int) ($job['ats_job_id'] ?? $job['id']);
//         });

//         $mappedJobs = collect($mappedJobs)
//             ->map(function ($job) use ($atsJobsByAtsId) {
//                 $atsJobId = $job['ats_job_id'] ?? null;

//                 if ($atsJobId && $atsJobsByAtsId->has((int) $atsJobId)) {
//                     $atsVersion = $atsJobsByAtsId->get((int) $atsJobId);

//                     if (! empty($atsVersion['job_post_date'])) {
//                         $job['job_post_date'] = $atsVersion['job_post_date'];
//                     }
//                     if (! empty($atsVersion['updated_at'])) {
//                         $job['updated_at'] = $atsVersion['updated_at'];
//                     }
//                 }

//                 return $job;
//             });

//         $alreadyPresentAtsIds = $mappedJobs
//             ->pluck('ats_job_id')
//             ->filter()
//             ->map(fn ($id) => (int) $id)
//             ->unique()
//             ->values()
//             ->toArray();

//         $atsJobsNotAlreadyPresent = collect($atsJobs)
//             ->reject(function ($job) use ($alreadyPresentAtsIds) {
//                 $atsJobId = (int) ($job['ats_job_id'] ?? $job['id']);
//                 return in_array($atsJobId, $alreadyPresentAtsIds, true);
//             });

//         $mappedJobs = $mappedJobs
//             ->concat($atsJobsNotAlreadyPresent)
//             ->values()
//             ->toArray();

//         /*
//         |--------------------------------------------------------------------------
//         | Strict Job Source Validation
//         |--------------------------------------------------------------------------
//         | ats_posted_workassist_job is valid only when a published ATS job mapping
//         | exists with both ats_job_id and external_job_id. A matching numeric job
//         | ID in ATS and Workassist alone must never make it an ATS-posted job.
//         */
//         $mappedJobs = collect($mappedJobs)->filter(fn ($job) => in_array($job['job_source'] ?? null, $jobSource === 'all' ? ['ats_jobs_only', 'ats_posted_workassist_job'] : [$jobSource], true))->values()->all();

//         if ($jobSource === 'ats_posted_workassist_job') {
//             $mappedJobs = collect($mappedJobs)
//                 ->filter(function ($job) {
//                     $mapping = $job['workassist_mapping'] ?? null;

//                     return ($job['job_source'] ?? null) === 'ats_posted_workassist_job'
//                         && is_array($mapping)
//                         && ! empty($mapping['ats_job_id'])
//                         && ! empty($mapping['external_job_id'])
//                         && ($mapping['sync_status'] ?? null) === 'published';
//                 })
//                 ->values()
//                 ->toArray();
//         }

//         $allJobKeys = collect($mappedJobs)->map(function ($job) {
//             return [
//                 'job_source' => $job['job_source'] ?? null,
//                 'job_id' => $job['job_source'] === 'workassist_job'
//                     ? null
//                     : ($job['ats_job_id'] ?? $job['id'] ?? null),
//                 'external_job_id' => $job['job_source'] === 'workassist_job'
//                     ? ($job['workassist_job_id'] ?? $job['id'] ?? null)
//                     : null,
//             ];
//         });

//         $pipelineMappings = JobPipelineMapping::with([
//                 'pipeline:id,name,description,is_default,status',
//                 'pipeline.stages:id,pipeline_id,name,slug,status'
//             ])
//             ->where('status', 'active')
//             ->where(function ($q) use ($allJobKeys) {
//                 foreach ($allJobKeys as $jobKey) {
//                     if ($jobKey['job_source'] === 'workassist_job') {
//                         $q->orWhere(function ($sub) use ($jobKey) {
//                             $sub->where('job_source', 'workassist_job')
//                                 ->where('external_job_id', $jobKey['external_job_id']);
//                         });
//                     } else {
//                         $q->orWhere(function ($sub) use ($jobKey) {
//                             $sub->where('job_source', $jobKey['job_source'])
//                                 ->where('job_id', $jobKey['job_id']);
//                         });
//                     }
//                 }
//             })
//             ->get();

//         $candidateCounts = CandidatePipelineMapping::select(
//                 'job_source',
//                 'job_id',
//                 'external_job_id',
//                 DB::raw('COUNT(*) as total_candidates')
//             )
//             ->where('status', 'active')
//             ->groupBy('job_source', 'job_id', 'external_job_id')
//             ->get();

//         $localAtsJobIdsForCompanyModule = collect($mappedJobs)
//             ->pluck('ats_job_id')
//             ->filter()
//             ->map(fn ($id) => (int) $id)
//             ->unique()
//             ->values()
//             ->toArray();

//         $localAtsJobsForCompanyModule = empty($localAtsJobIdsForCompanyModule)
//             ? collect()
//             : JobBasicDetail::with([
//                 'companyDetail:id,job_basic_detail_id,company_id,primary_hr_contact_id,external_hr_contact_id,visibility_type',
//                 'companyDetail.company:id,company_code,company_name,legal_name,industry,status',
//                 'companyDetail.primaryHr:id,company_id,full_name,work_email,designation,status,is_primary',
//                 'companyDetail.externalHr:id,company_id,full_name,work_email,designation,status,is_primary',
//                 'visibilityUsers:id,first_name,last_name,email,mobile_country_code,mobile_number,status',
//                 'internalRecruiterResponsibilities:id,job_basic_detail_id,user_id,job_approval,sourcing,cv_approval',
//                 'internalRecruiterResponsibilities.user:id,first_name,last_name,email,mobile_country_code,mobile_number,status',
//             ])
//                 ->whereIn('id', $localAtsJobIdsForCompanyModule)
//                 ->get()
//                 ->keyBy('id');

//         $mappedJobs = collect($mappedJobs)->map(function ($job) use ($pipelineMappings, $candidateCounts, $localAtsJobsForCompanyModule) {
//             $jobSource = $job['job_source'] ?? null;

//             $jobId = $jobSource === 'workassist_job'
//                 ? null
//                 : ($job['ats_job_id'] ?? $job['id'] ?? null);

//             $externalJobId = $jobSource === 'workassist_job'
//                 ? ($job['workassist_job_id'] ?? $job['id'] ?? null)
//                 : null;

//             $pipelineMapping = $pipelineMappings->first(function ($mapping) use ($jobSource, $jobId, $externalJobId) {
//                 if ($jobSource === 'workassist_job') {
//                     return $mapping->job_source === 'workassist_job'
//                         && (int) $mapping->external_job_id === (int) $externalJobId;
//                 }

//                 return $mapping->job_source === $jobSource
//                     && (int) $mapping->job_id === (int) $jobId;
//             });

//             $candidateCount = $candidateCounts->first(function ($row) use ($jobSource, $jobId, $externalJobId) {
//                 if ($jobSource === 'workassist_job') {
//                     return $row->job_source === 'workassist_job'
//                         && (int) $row->external_job_id === (int) $externalJobId;
//                 }

//                 return $row->job_source === $jobSource
//                     && (int) $row->job_id === (int) $jobId;
//             });

//             if (! array_key_exists('company_module', $job)) {
//                 $localAtsJob = ! empty($job['ats_job_id'])
//                     ? ($localAtsJobsForCompanyModule[(int) $job['ats_job_id']] ?? null)
//                     : null;

//                 $job['company_module'] = $localAtsJob
//                     ? $this->formatJobCompanyModule($localAtsJob)
//                     : null;
//             }

//             $job['is_pipeline_aligned'] = $pipelineMapping ? true : false;

//             $job['pipeline_details'] = $pipelineMapping ? [
//                 'mapping_id' => $pipelineMapping->id,
//                 'pipeline_id' => $pipelineMapping->pipeline_id,
//                 'pipeline_name' => $pipelineMapping->pipeline?->name,
//                 'pipeline_status' => $pipelineMapping->pipeline?->status,
//                 'stages_count' => $pipelineMapping->pipeline
//                     ? $pipelineMapping->pipeline->stages->where('status', 'active')->count()
//                     : 0,
//                 'candidates_count' => (int) ($candidateCount->total_candidates ?? 0),
//             ] : null;

//             return $job;
//         })->values()->toArray();

//         if ($selectedDepartmentIds->isNotEmpty()) {
//             $mappedJobs = collect($mappedJobs)->filter(function ($job) use ($selectedDepartmentIds) {
//                 $jobDepartmentIds = collect($job['departments'] ?? [])
//                     ->pluck('id')
//                     ->map(fn ($id) => (int) $id)
//                     ->toArray();

//                 return count(array_intersect($selectedDepartmentIds->toArray(), $jobDepartmentIds)) > 0;
//             })->values()->toArray();
//         }

//         $masterData['companies'] = $companyMaster
//             ->map(fn ($name) => ['id' => $name, 'name' => $name])
//             ->values()
//             ->toArray();

//         if ($request->filled('company_search')) {
//             $companySearch = trim((string) $request->company_search);
//             $mappedJobs = collect($mappedJobs)->filter(function ($job) use ($companySearch) {
//                 $companyName = data_get($job, 'company_module.company.name')
//                     ?? data_get($job, 'company_module.company.company_name')
//                     ?? data_get($job, 'company_module.company_name')
//                     ?? data_get($job, 'company_name')
//                     ?? data_get($job, 'recruiter.company_name');

//                 return is_string($companyName) && stripos($companyName, $companySearch) !== false;
//             })->values()->toArray();
//         }

//         $mappedJobs = collect($mappedJobs);

//         switch ($sortBy) {
//             case 'old_to_new':
//                 $mappedJobs = $mappedJobs->sortBy(fn ($job) => $this->getJobPostDateTimestamp($job))->values();
//                 break;
//             case 'a_to_z':
//                 $mappedJobs = $mappedJobs->sortBy(fn ($job) => strtolower($job['job_title'] ?? ''))->values();
//                 break;
//             case 'z_to_a':
//                 $mappedJobs = $mappedJobs->sortByDesc(fn ($job) => strtolower($job['job_title'] ?? ''))->values();
//                 break;
//             case 'new_to_old':
//             default:
//                 $mappedJobs = $mappedJobs->sortByDesc(fn ($job) => [$this->getJobPostDateTimestamp($job), (int) ($job['ats_job_id'] ?? $job['id'])])->values();
//                 break;
//         }

//         // Count the complete authorized, filtered and deduplicated ATS result.
//         $mappedJobs = $mappedJobs->unique(fn ($job) => (int) ($job['ats_job_id'] ?? $job['id']))->values();
//         $finalTotal = $mappedJobs->count();
//         $mappedJobs = $mappedJobs->forPage($page, $perPage)->values()->all();

//         /*
//         |--------------------------------------------------------------------------
//         | Final Page Record Limit
//         |--------------------------------------------------------------------------
//         | Keep the existing pagination response exactly the same, but make sure
//         | the last page never returns more rows than the remaining total records.
//         | Example: total 39, per_page 10, page 4 => only 9 records.
//         */
//         $remainingPageRecords = max(
//             0,
//             $finalTotal - (($page - 1) * $perPage)
//         );

//         $currentPageRecordLimit = min(
//             $perPage,
//             $remainingPageRecords
//         );

//         $mappedJobs = collect($mappedJobs)
//             ->take($currentPageRecordLimit)
//             ->values()
//             ->toArray();

//         // Trim only unused display fields; preserve all existing boolean flags.
//         $mappedJobs = collect($mappedJobs)->map(function ($job) {
//             $job['company_name'] = data_get($job, 'company_module.company.name')
//                     ?? data_get($job, 'company_module.company.company_name')
//                 ?? data_get($job, 'company_module.company_name')
//                 ?? data_get($job, 'company_name')
//                 ?? data_get($job, 'recruiter.company_name');

//             $fields = [
//                 'id', 'ats_job_id', 'workassist_job_id', 'job_source',
//                 'job_title', 'slug', 'industry_id', 'industry_name', 'specialization_id', 'specialization_name', 'recruiter_id', 'recruiter',
//                 'locations', 'location', 'experience', 'applications_count',
//                 'is_pipeline_aligned', 'pipeline_details',
//                 'status_id', 'status_name', 'change_status',
//                 'status_change_allowed', 'edit_allowed', 'approved_by',
//                 'created_on', 'created_at', 'job_post_date',
//                 'job_type', 'job_type_id', 'department_ids',
//                 'company_name', 'company_module',
//             ];

//             // Never drop any existing true/false flag, regardless of its name.
//             foreach ($job as $key => $value) {
//                 if (is_bool($value)) {
//                     $fields[] = $key;
//                 }
//             }

//             $result = array_intersect_key($job, array_flip($fields));

//             if (isset($result['recruiter']) && is_array($result['recruiter'])) {
//                 $result['recruiter'] = array_filter(
//                     $result['recruiter'],
//                     fn ($value, $key) => in_array($key, ['id', 'name', 'first_name', 'last_name', 'profile_image'], true) || is_bool($value),
//                     ARRAY_FILTER_USE_BOTH
//                 );
//             }

//             if (isset($result['approved_by']) && is_array($result['approved_by'])) {
//                 $result['approved_by'] = array_filter(
//                     $result['approved_by'],
//                     fn ($value, $key) => in_array($key, ['id', 'name', 'first_name', 'last_name', 'profile_image', 'designation'], true) || is_bool($value),
//                     ARRAY_FILTER_USE_BOTH
//                 );
//             }

//             if (isset($result['pipeline_details']) && is_array($result['pipeline_details'])) {
//                 $result['pipeline_details'] = array_filter(
//                     $result['pipeline_details'],
//                     fn ($value, $key) => in_array($key, ['mapping_id', 'pipeline_id', 'pipeline_name'], true) || is_bool($value),
//                     ARRAY_FILTER_USE_BOTH
//                 );
//             }

//             return $result;
//         })->values()->toArray();

//         $pagination = new \Illuminate\Pagination\LengthAwarePaginator(
//             $mappedJobs, $finalTotal, $perPage, $page,
//             ['path' => $request->url(), 'query' => $request->except('page')]
//         );
//         data_set($responseData, 'data.jobs', $pagination->toArray());
//         data_set($responseData, 'data.jobs.data', $mappedJobs);
//         data_set($responseData, 'data.jobs.current_page', $page);
//         data_set($responseData, 'data.jobs.per_page', $perPage);
//         data_set($responseData, 'data.jobs.total', $finalTotal);
//         data_set($responseData, 'data.jobs.last_page', max((int) ceil($finalTotal / $perPage), 1));
//         data_set($responseData, 'data.jobs.from', count($mappedJobs) > 0 ? (($page - 1) * $perPage) + 1 : null);
//         data_set($responseData, 'data.jobs.to', count($mappedJobs) > 0 ? (($page - 1) * $perPage) + count($mappedJobs) : null);
//         data_set($responseData, 'data.master_data', $masterData);
//         data_forget($responseData, 'data.filters');

//         return response()->json($responseData, 200);

//         } else {
//             return response()->json(
//                 data_res(422, 'Invalid or missing job source.', null),
//                 422
//             );
//         }

//     } catch (Exception $e) {
//         Log::error('ATS job list Workassist API error: ' . $e->getMessage(), [
//             'line' => $e->getLine(),
//             'file' => $e->getFile(),
//         ]);

//         return response()->json(
//             data_res(500, Config::get('api_messages.went_wrong'), null),
//             500
//         );
//     }
// }



public function job_list(Request $request)
{
    try {
        $user = $request->user();
        $isSuperAdmin = $user->hasRole('super-admin');
        $jobSource = $request->input('job_source');
        // Preserve the existing source-filter payloads used by the ATS tab.
        $atsSourceFilter = $request->input('job_source_filter', 'ats_all');
        if (in_array($jobSource, ['ats_jobs_only', 'ats_posted_workassist_job'], true)) {
            $atsSourceFilter = $jobSource;
            $jobSource = 'ats_all';
        }

        if ($jobSource === 'workassist_job') {
            $visibleUserIds = $isSuperAdmin
                ? User::where('organization_id', $user->organization_id)->pluck('id')->all()
                : [(int) $user->id];

            $selectedDepartmentIds = collect($request->input('department_ids', []))
                ->when($request->filled('department_id'), fn ($ids) => $ids->push($request->department_id))
                ->filter()->map(fn ($id) => (int) $id)->unique()->values();

            $departmentUserIds = $visibleUserIds;
            if ($selectedDepartmentIds->isNotEmpty()) {
                $departmentUserIds = User::whereIn('id', $visibleUserIds)
                    ->whereHas('departments', fn ($q) => $q->whereIn('departments.id', $selectedDepartmentIds->all()))
                    ->pluck('id')->all();
            }

            $recruiterMappings = AtsUserRecruiterMapping::query()
                ->where('organization_id', $user->organization_id)
                ->whereIn('ats_user_id', $departmentUserIds)
                ->where('external_platform', 'workassist')
                ->where('is_active', true)->whereNotNull('external_recruiter_id')->get();
            $externalRecruiterIds = $recruiterMappings->pluck('external_recruiter_id')
                ->map(fn ($id) => (int) $id)->filter()->unique()->values()->all();

            $excludeExternalJobIds = $this->atsWorkassistJobMappingQuery()
                ->where('sync_status', 'published')->whereNotNull('external_job_id')
                ->distinct()->pluck('external_job_id')->map(fn ($id) => (int) $id)->all();

            $page = max((int) $request->get('page', 1), 1);
            $perPage = max((int) $request->get('per_page', 10), 1);

            // Default request: latest 10 jobs. Filters are applied in Workassist before pagination.
            $sortBy = $request->input('sort_by') ?: 'new_to_old';
            $workassistPayload = [
                'job_source' => 'workassist_job',
                'external_recruiter_ids' => $externalRecruiterIds ?: [-1],
                'shared_external_job_ids' => [],
                'exclude_external_job_ids' => $excludeExternalJobIds,
                'location_id' => $request->location_id,
                'search' => $request->search,
                'job_title' => $request->job_title,
                'industry_id' => $request->industry_id,
                'specialization_id' => $request->specialization_id,
                'job_type' => $request->job_type,
                'job_type_id' => $request->job_type_id,
                'status_id' => $request->filled('status_id') ? (int) $request->status_id : null,
                'status_name' => $request->status_name,
                'recruiter_id' => $isSuperAdmin && $request->filled('recruiter_id') ? (int) $request->recruiter_id : null,
                'location' => $request->location,
                'from_date' => $request->from_date,
                'to_date' => $request->to_date,
                'sort_by' => $sortBy,
                'per_page' => $perPage,
                'page' => $page,
            ];

            $response = Http::connectTimeout(5)->timeout(60)->retry(2, 1000)
                ->withHeaders([
                    'authkey' => env('WORKASSIST_ATS_AUTH_KEY', 'yPehu2u7yBe9eguuyAeAugeHaQynuRuyuvyp'),
                    'Accept' => 'application/json',
                ])->post(rtrim(env('WORKASSIST_API_URL'), '/') . '/api/v1/ats/recruiter/jobs', $workassistPayload);
            if (! $response->successful() || ! is_array(data_get($response->json(), 'data.jobs.data'))) {
                throw new Exception('Unable to fetch jobs from Workassist.');
            }
            $responseData = $response->json();
            $masterData = data_get($responseData, 'data.master_data', []);
            $masterRecruiterIds = collect($masterData['recruiters'] ?? [])->pluck('id')->map(fn ($id) => (int) $id)->all();
            $masterUserIds = $recruiterMappings->filter(fn ($m) => in_array((int) $m->external_recruiter_id, $masterRecruiterIds, true))->pluck('ats_user_id')->unique()->all();
            $masterData['departments'] = User::with('departments:id,name')->whereIn('id', $masterUserIds)->get()
                ->flatMap(fn ($u) => $u->departments)->unique('id')->map(fn ($d) => ['id' => $d->id, 'name' => $d->name])->values()->all();
            unset($masterData['job_source'], $masterData['companies'], $masterData['other_recruiters_visibility_all']);
            if (! $isSuperAdmin) {
                unset($masterData['recruiters']);
            }
            if ($request->filled('location_search')) {
                $masterData['locations'] = collect($masterData['locations'] ?? [])
                    ->filter(fn ($location) => stripos($location['name'] ?? $location['city_name'] ?? '', trim((string) $request->location_search)) !== false)->values()->all();
            }
            $mappedJobs = collect(data_get($responseData, 'data.jobs.data', []))->map(function ($job) use ($isSuperAdmin) {
                $job['id'] = $this->getWorkassistJobIdFromApiJob($job);
                $job['workassist_job_id'] = $job['id'];
                $job['ats_job_id'] = null;
                $job['job_source'] = 'workassist_job';
                $job['is_workassist_job'] = true;
                $job['is_ats_posted_job'] = false;
                $job['is_ats_job_only'] = false;
                $job['status_change_allowed'] = false;
                $job['edit_allowed'] = $isSuperAdmin;
                $job['company_module'] = null;
                $job['is_pipeline_aligned'] = false;
                $job['pipeline_details'] = null;
                if (is_array($job['approved_by'] ?? null)) {
                    $job['approved_by']['designation'] = $job['approved_by']['designation'] ?? [];
                }
                return $job;
            })->values()->all();
        // Trim only unused display fields; preserve all existing boolean flags.
        $mappedJobs = collect($mappedJobs)->map(function ($job) {
            $job['company_name'] = data_get($job, 'company_module.company.name')
                    ?? data_get($job, 'company_module.company.company_name')
                ?? data_get($job, 'company_module.company_name')
                ?? data_get($job, 'company_name')
                ?? data_get($job, 'recruiter.company_name');

            $fields = [
                'id', 'ats_job_id', 'workassist_job_id', 'job_source',
                'job_title', 'slug', 'industry_id', 'industry_name', 'specialization_id', 'specialization_name', 'recruiter_id', 'recruiter',
                'locations', 'location', 'experience', 'applications_count',
                'is_pipeline_aligned', 'pipeline_details',
                'status_id', 'status_name', 'change_status',
                'status_change_allowed', 'edit_allowed', 'approved_by',
                'created_on', 'created_at', 'job_post_date',
                'job_type', 'job_type_id', 'department_ids',
                'company_name', 'company_module',
            ];

            // Never drop any existing true/false flag, regardless of its name.
            foreach ($job as $key => $value) {
                if (is_bool($value)) {
                    $fields[] = $key;
                }
            }

            $result = array_intersect_key($job, array_flip($fields));

            if (isset($result['recruiter']) && is_array($result['recruiter'])) {
                $result['recruiter'] = array_filter(
                    $result['recruiter'],
                    fn ($value, $key) => in_array($key, ['id', 'name', 'first_name', 'last_name', 'profile_image'], true) || is_bool($value),
                    ARRAY_FILTER_USE_BOTH
                );
            }

            if (isset($result['approved_by']) && is_array($result['approved_by'])) {
                $result['approved_by'] = array_filter(
                    $result['approved_by'],
                    fn ($value, $key) => in_array($key, ['id', 'name', 'first_name', 'last_name', 'profile_image', 'designation'], true) || is_bool($value),
                    ARRAY_FILTER_USE_BOTH
                );
            }

            if (isset($result['pipeline_details']) && is_array($result['pipeline_details'])) {
                $result['pipeline_details'] = array_filter(
                    $result['pipeline_details'],
                    fn ($value, $key) => in_array($key, ['mapping_id', 'pipeline_id', 'pipeline_name'], true) || is_bool($value),
                    ARRAY_FILTER_USE_BOTH
                );
            }

            return $result;
        })->values()->toArray();

            // Keep Workassist's unpaginated summary; never count mapped page rows.
            // Workassist-only summary visibility.
            data_forget($responseData, 'data.summary.overall_ats_posted_jobs');
            data_forget($responseData, 'data.summary.status_counts');
            unset($masterData['departments']);
            if (! $isSuperAdmin) {
                data_forget($responseData, 'data.summary.overall_workassist_jobs');
            }
            // START: APPROVAL QUERY SECTION

$mappedJobs = collect($mappedJobs)
    ->map(function ($job) {
        $job['query'] = null;

        return $job;
    })
    ->values()
    ->all();

// END: APPROVAL QUERY SECTION

            data_set($responseData, 'data.jobs.data', $mappedJobs);
            data_set($responseData, 'data.master_data', $masterData);
            data_forget($responseData, 'data.filters');
            return response()->json($responseData, 200);
        } elseif ($jobSource === 'ats_all') {
        $user = $request->user();
        // Super admins see every job. Normal users see their own ATS jobs,
        // organization jobs visible to all, and jobs tagged for permissions.
        $isSuperAdmin = $user->hasRole('super-admin');
        $visibleUserIds = $isSuperAdmin
            ? User::where('organization_id', $user->organization_id)->pluck('id')->all()
            : [(int) $user->id];

        $allowedAtsJobIds = $isSuperAdmin
            ? null
            : JobBasicDetail::query()
                ->where(function ($query) use ($user) {
                    $query->where('recruiter_id', $user->id)
                        ->orWhere(function ($visibleToAll) use ($user) {
                            $visibleToAll->whereIn('recruiter_id', User::query()
                                ->where('organization_id', 1)
                                ->select('id'))
                                ->whereHas('companyDetail', function ($company) {
                                    $company->where('visibility_type', 'all');
                                });
                        })
                        ->orWhereHas('visibilityUsers', function ($visibility) use ($user) {
                            $visibility->where('users.id', $user->id);
                        })
                        ->orWhereHas('internalRecruiterResponsibilities', function ($responsibility) use ($user) {
                            $responsibility->where('user_id', $user->id)
                                ->where(function ($permissions) {
                                    $permissions->where('sourcing', 1)
                                        ->orWhere('job_approval', 1)
                                        ->orWhere('cv_approval', 1);
                                });
                        });
                })
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values()
                ->toArray();

        // Resolve permissions by ATS job owner, never by the publisher account.
        $accessibleOwnerIds = $isSuperAdmin
            ? User::query()->pluck('id')->all()
            : JobBasicDetail::query()->whereIn('id', $allowedAtsJobIds)
                ->pluck('recruiter_id')->push($user->id)->unique()->all();
        $visibleUserIds = $accessibleOwnerIds;
        $showOtherRecruitersSharedJobs = ! $isSuperAdmin;

        $statusId = $request->filled('status_id')
            ? (int) $request->status_id
            : null;

        $sortBy = $request->filled('sort_by')
            ? $request->sort_by
            : 'new_to_old';

        $page = max((int) $request->get('page', 1), 1);
        $perPage = max((int) $request->get('per_page', 10), 1);

        $selectedDepartmentIds = collect($request->input('department_ids', []))
            ->when($request->filled('department_id'), function ($collection) use ($request) {
                return $collection->push($request->department_id);
            })
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        $departmentUserIds = $visibleUserIds;

        if ($selectedDepartmentIds->isNotEmpty()) {
            $departmentUserIds = User::whereIn('id', $visibleUserIds)
                ->whereHas('departments', function ($q) use ($selectedDepartmentIds) {
                    $q->whereIn('departments.id', $selectedDepartmentIds->toArray());
                })
                ->pluck('id')
                ->toArray();

            if (empty($departmentUserIds)) {
                $departmentUserIds = [-1];
            }
        }

        // Recruiter and department filters intersect the authorized ATS jobs.
        $listingPermissionQuery = JobBasicDetail::query()
            ->when(! $isSuperAdmin, fn ($q) => $q->whereIn('id', $allowedAtsJobIds));
        if ($selectedDepartmentIds->isNotEmpty()) {
            $listingPermissionQuery->whereIn('recruiter_id', $departmentUserIds);
        }
        if ($request->filled('recruiter_id')) {
            $selectedAtsOwnerIds = AtsUserRecruiterMapping::query()
                ->where('external_platform', 'workassist')
                ->where('is_active', true)
                ->where('external_recruiter_id', (int) $request->recruiter_id)
                ->pluck('ats_user_id')->unique()->all();
            $listingPermissionQuery->whereIn('recruiter_id', $selectedAtsOwnerIds);
        }
        $listingAtsJobIds = (clone $listingPermissionQuery)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $workassistJobsForSync = collect();

        $mappedJobsForSync = $this->atsWorkassistJobMappingQuery()
            ->when(! $isSuperAdmin, function ($query) use ($allowedAtsJobIds) {
                $query->whereIn('ats_job_id', ! empty($allowedAtsJobIds) ? $allowedAtsJobIds : [-1]);
            })
            ->where('sync_status', 'published')
            ->where('external_job_id', '>', 0)
            ->get();

        $verifiedMappingIds = $mappedJobsForSync->pluck('id')->all();
        if ($mappedJobsForSync->isNotEmpty()) {
            try {
                $statusResponse = Http::withHeaders([
                    'authkey' => env('WORKASSIST_ATS_AUTH_KEY', 'yPehu2u7yBe9eguuyAeAugeHaQynuRuyuvyp'),
                    'Accept' => 'application/json',
              
                ])->post(rtrim(env('WORKASSIST_API_URL'), '/') . '/api/v1/ats/job-status-details', [
                    'external_job_ids' => $mappedJobsForSync->pluck('external_job_id')->values()->toArray(),
                ]);

                if (! $statusResponse->successful() || ! is_array(data_get($statusResponse->json(), 'data.jobs'))) {
                    throw new \RuntimeException('Unable to verify Workassist job source.');
                }
                if ($statusResponse->successful()) {
                    $workassistJobs = collect(data_get($statusResponse->json(), 'data.jobs', []));

                    $missingFlagCount = $workassistJobs->filter(fn ($job) => ! is_array($job) || ! array_key_exists('is_ats_posted', $job))->count();
                    if ($missingFlagCount > 0) {
                        Log::warning('ATS job list: Workassist status response missing is_ats_posted.', [
                            'missing_flag_count' => $missingFlagCount,
                        ]);
                    }
                    $workassistJobsForSync = $workassistJobs->filter(fn ($job) => is_array($job) && in_array($job['is_ats_posted'] ?? null, [1, '1', true], true))->values();

                    $syncJobsByExternalId = $workassistJobsForSync->keyBy('external_job_id');
                    $statusUpdateGroups = [];
                    foreach ($mappedJobsForSync as $mapping) {
                        $workassistJob = $syncJobsByExternalId->get($mapping->external_job_id);

                        if (! $workassistJob) {
                            continue;
                        }

                        $values = [
                            'status_id' => $workassistJob['status_id'],
                            'admin_status_id' => $workassistJob['admin_status_id'] ?? $workassistJob['status_id'],
                            'is_published' => $workassistJob['is_published'] ?? null,
                        ];
                        $groupKey = serialize($values);
                        $statusUpdateGroups[$groupKey]['values'] = $values;
                        $statusUpdateGroups[$groupKey]['ids'][] = $mapping->ats_job_id;
                    }
                    foreach ($statusUpdateGroups as $group) {
                        foreach (array_chunk(array_unique($group['ids']), 500) as $ids) {
                            JobBasicDetail::whereIn('id', $ids)
                                ->where(function ($query) use ($group) {
                                    foreach ($group['values'] as $column => $value) {
                                        $query->orWhereRaw("NOT (`{$column}` <=> ?)", [$value]);
                                    }
                                })
                                ->update($group['values']);
                        }
                    }
                }
            } catch (Exception $e) {
                Log::error('ATS job list status sync error: ' . $e->getMessage());
            }
        }

        // Published mappings determine source; the WA flag is required only for status synchronization.
        $verifiedMappingQuery = fn () => $this->atsWorkassistJobMappingQuery()->whereIn('id', $verifiedMappingIds);

        $atsMappedExternalJobIds = $verifiedMappingQuery()
            ->whereIn('ats_job_id', $listingAtsJobIds)
            ->where('sync_status', 'published')->whereNotNull('external_job_id')
            ->pluck('external_job_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
        // Exact authorized external job IDs are the sole WA listing scope.
        $externalRecruiterIds = [-1];
        $sharedExternalIds = $atsMappedExternalJobIds;

        $jobSource = $atsSourceFilter;
        if (! in_array($jobSource, ['ats_jobs_only', 'ats_posted_workassist_job'], true)) {
            $jobSource = 'all';
        }

        $externalJobIdsFilter = null;
        $excludeExternalJobIdsFilter = null;

        if (in_array($jobSource, ['all', 'ats_posted_workassist_job'], true)) {
            $externalJobIdsFilter = ! empty($atsMappedExternalJobIds) ? $atsMappedExternalJobIds : [-1];
        }

        if ($jobSource === 'workassist_job') {
            $excludeExternalJobIdsFilter = ! empty($atsMappedExternalJobIds) ? $atsMappedExternalJobIds : null;
        }

        if ($jobSource === 'ats_jobs_only') {
            $externalJobIdsFilter = [-1];
        }

        // Include ATS-posted Workassist jobs whose ATS company matches company_search.
        // This is independent of the Workassist recruiter's own company name.
        $companyMatchedExternalJobIds = [];
        if ($request->filled('company_search')) {
            $companySearchForMapping = trim((string) $request->company_search);
            $companyMatchedAtsJobIds = JobBasicDetail::query()
                ->when(! $isSuperAdmin, function ($query) use ($allowedAtsJobIds) {
                    $query->whereIn('id', ! empty($allowedAtsJobIds) ? $allowedAtsJobIds : [-1]);
                })
                ->whereHas('companyDetail.company', function ($query) use ($companySearchForMapping) {
                    $query->where('company_name', 'like', '%' . $companySearchForMapping . '%');
                })
                ->pluck('id');

            if ($companyMatchedAtsJobIds->isNotEmpty()) {
                $companyMatchedExternalJobIds = $verifiedMappingQuery()
                    ->whereIn('ats_job_id', $companyMatchedAtsJobIds->all())
                    ->whereIn('ats_job_id', $listingAtsJobIds)
                    ->where('sync_status', 'published')
                    ->whereNotNull('external_job_id')
                    ->pluck('external_job_id')
                    ->map(fn ($id) => (int) $id)
                    ->unique()
                    ->values()
                    ->toArray();
            }
        }

        // Visibility-all and permission-tagged jobs are both accessible.
        $sharedOnlyView = false;

        $workassistPayload = [
            'ats_source_scope' => true,
            'external_recruiter_ids' => $externalRecruiterIds,
            'shared_external_job_ids' => $jobSource === 'ats_jobs_only' || $jobSource === 'workassist_job' ? [] : $sharedExternalIds,
            'summary_login_external_recruiter_ids' => AtsUserRecruiterMapping::where('ats_user_id', $user->id)
                ->where('external_platform', 'workassist')
                ->where('is_active', true)
                ->pluck('external_recruiter_id')->filter()->values()->toArray(),
            'external_job_ids' => $externalJobIdsFilter,
            'exclude_external_job_ids' => $excludeExternalJobIdsFilter,

            'search' => $request->search,
            'job_title' => $request->job_title,
            'industry_id' => $request->industry_id,
            'specialization_id' => $request->specialization_id,
            'company_search' => $request->company_search,
            'company_matched_external_job_ids' => $companyMatchedExternalJobIds,
            'job_type' => $request->job_type,
            'job_type_id' => $request->job_type_id,
            'status_id' => $statusId,
            'status_name' => $request->status_name,
            'recruiter_id' => null, // ATS owner filter already applied to mapped IDs.
            'location' => $request->location,
            'from_date' => $request->from_date,
            'to_date' => $request->to_date,
            'sort_by' => $sortBy,
            'per_page' => max(1, count($atsMappedExternalJobIds)),
            'page' => 1,
        ];

        $response = Http::connectTimeout(5)
            ->timeout(15)
            ->timeout(60)
            ->retry(2, 1000)
            ->withHeaders([
                'authkey' => env('WORKASSIST_ATS_AUTH_KEY', 'yPehu2u7yBe9eguuyAeAugeHaQynuRuyuvyp'),
                'Accept' => 'application/json',
            ])
            ->post(
                rtrim(env('WORKASSIST_API_URL'), '/') . '/api/v1/ats/recruiter/jobs',
                $workassistPayload
            );

        if (! $response->successful()) {
            throw new Exception('Unable to fetch jobs from Workassist.');
        }

        $responseData = $response->json();

        $masterData = data_get($responseData, 'data.master_data', []);
        if (! $isSuperAdmin) {
            $masterData['other_recruiters_visibility_all'] = [
                ['value' => 1, 'label' => 'Yes'],
                ['value' => 0, 'label' => 'No'],
            ];
        } else {
            unset($masterData['other_recruiters_visibility_all']);
        }

        // Masters use the complete authorized ATS scope, not listing filters or page.
        $masterPublishedIds = $verifiedMappingQuery()
            ->where('sync_status', 'published')->whereNotNull('external_job_id')
            ->select('ats_job_id');
        $masterJobsQuery = JobBasicDetail::query()
            ->when(! $isSuperAdmin, fn ($q) => $q->whereIn('id', $allowedAtsJobIds));
        if ($jobSource === 'ats_jobs_only') {
            $masterJobsQuery->whereNotIn('id', clone $masterPublishedIds);
        } elseif ($jobSource === 'ats_posted_workassist_job') {
            $masterJobsQuery->whereIn('id', clone $masterPublishedIds);
        }
        $masterJobs = $masterJobsQuery->with([
            'status:id,name', 'industry:id,name',
            'jobLocation:id,state_id,city_name', 'jobLocation.state:id,state_name',
            'primaryResponsibilityDetail.jobType:id,name',
            'companyDetail.company:id,company_name',
        ])->get();
        $masterOptions = function ($items) {
            return collect($items)->filter(fn ($item) => data_get($item, 'id') !== null && filled(data_get($item, 'name')))
                ->map(fn ($item) => ['id' => data_get($item, 'id'), 'name' => data_get($item, 'name')])
                ->unique('id')->sortBy('name')->values()->all();
        };
        $masterData['statuses'] = $masterOptions($masterJobs->pluck('status'));
        $masterData['industries'] = $masterOptions($masterJobs->pluck('industry'));
        $masterData['locations'] = $masterOptions($masterJobs->flatMap(fn ($job) => $job->jobLocation)
            ->map(fn ($location) => ['id' => $location->id, 'name' => $location->state?->state_name
                ? $location->city_name . '-' . $location->state->state_name : $location->city_name]));
        $masterData['job_types'] = $masterOptions($masterJobs->flatMap(function ($job) {
            $types = $job->primaryResponsibilityDetail?->jobType;
            return $types instanceof \Illuminate\Support\Collection ? $types : ($types ? [$types] : []);
        }));
        $companyMaster = $masterJobs->map(fn ($job) => data_get($job, 'companyDetail.company.company_name'))
            ->filter()->unique(fn ($name) => mb_strtolower(trim((string) $name)))->values();
        $masterOwnerIds = $masterJobs->pluck('recruiter_id')->filter()->unique()->all();
        if ($request->filled('location_search')) {
            $locationSearch = trim((string) $request->location_search);
            $masterData['locations'] = collect($masterData['locations'])
                ->filter(fn ($location) => stripos($location['name'], $locationSearch) !== false)->values()->all();
        }

        $atsUsers = User::with(['departments:id,name', 'workassistRecruiterMapping'])
            ->whereIn('id', $isSuperAdmin ? $visibleUserIds : JobBasicDetail::query()
                ->whereIn('id', $allowedAtsJobIds)
                ->pluck('recruiter_id')->push($user->id)->unique()->all())
            ->get();

        $userDepartmentsByUserId = $atsUsers->mapWithKeys(function ($u) {
            return [
                $u->id => $u->departments->map(function ($department) {
                    return [
                        'id' => $department->id,
                        'name' => $department->name,
                    ];
                })->values()->toArray()
            ];
        });

        $userDataByUserId = $atsUsers->mapWithKeys(function ($u) {
            return [
                $u->id => [
                    'id' => $u->id,
                    'name' => trim(($u->first_name ?? '') . ' ' . ($u->last_name ?? '')),
                    'email' => $u->email,
                    'mobile_number' => $u->mobile_number,
                ]
            ];
        });

        $workassistRecruiterMappings = AtsUserRecruiterMapping::whereIn('ats_user_id', $isSuperAdmin
                ? $visibleUserIds
                : $accessibleOwnerIds)
            ->where('external_platform', 'workassist')
            ->where('is_active', true)
            ->whereNotNull('external_recruiter_id')
            ->get();

        $atsUserIdByExternalRecruiterId = $workassistRecruiterMappings
            ->pluck('ats_user_id', 'external_recruiter_id');

        $workassistRecruiterMappingByExternalRecruiterId = $workassistRecruiterMappings
            ->keyBy('external_recruiter_id');

        // Organization-wide unique recruiter master, independent of page/jobs.
        $allMappingsForMaster = AtsUserRecruiterMapping::query()
            ->whereIn('ats_user_id', $masterOwnerIds)
            ->where('external_platform', 'workassist')
            ->where('is_active', true)
            ->whereNotNull('external_recruiter_id')
            ->get(['ats_user_id', 'external_recruiter_id']);
        $recruiterUsersForMaster = User::query()
            ->whereIn('id', $allMappingsForMaster->pluck('ats_user_id')->all())
            ->get(['id', 'first_name', 'last_name'])->keyBy('id');
        $masterData['recruiters'] = $allMappingsForMaster
            ->unique('external_recruiter_id')
            ->map(function ($mapping) use ($recruiterUsersForMaster) {
                $recruiter = $recruiterUsersForMaster->get((int) $mapping->ats_user_id);
                return [
                    'id' => (int) $mapping->external_recruiter_id,
                    'name' => $recruiter
                        ? trim(($recruiter->first_name ?? '') . ' ' . ($recruiter->last_name ?? ''))
                        : 'Recruiter #' . $mapping->external_recruiter_id,
                ];
            })->sortBy('name')->values()->all();

        $masterData['job_source'] = [
            ['id' => 'ats_all', 'name' => 'All Jobs'],
            ['id' => 'ats_jobs_only', 'name' => 'ATS Jobs Only'],
            ['id' => 'ats_posted_workassist_job', 'name' => 'ATS Posted Workassist Jobs'],
        ];

        $masterData['departments'] = $atsUsers->whereIn('id', $masterOwnerIds)
            ->flatMap(function ($u) {
                return $u->departments;
            })
            ->filter()
            ->unique('id')
            ->map(function ($department) {
                return [
                    'id' => $department->id,
                    'name' => $department->name,
                ];
            })
            ->values()
            ->toArray();

        // Use the already-fetched Workassist status response as an approver image fallback.
        $approvedByFromStatus = $workassistJobsForSync
            ->filter(fn ($row) => is_array($row) && ! empty($row['external_job_id']))
            ->keyBy(fn ($row) => (int) $row['external_job_id']);

        $jobs = data_get($responseData, 'data.jobs.data', []);

        $externalJobIds = collect($jobs)
            ->map(function ($job) {
                return $this->getWorkassistJobIdFromApiJob($job);
            })
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->toArray();

        $mappingsByExternalJobId = $verifiedMappingQuery()->whereIn('external_job_id', $externalJobIds)->whereIn('ats_job_id', $listingAtsJobIds)->get()->keyBy('external_job_id')
            ->filter(function ($mapping) {
                return $mapping
                    && ! empty($mapping->ats_job_id)
                    && ! empty($mapping->external_job_id)
                    && $mapping->sync_status === 'published';
            });

        // Resolve approvers once per page using Workassist recruiter mappings and ATS roles.
        $workassistApprovers = collect($jobs)
            ->pluck('approved_by')
            ->filter(fn ($approver) => is_array($approver) && ! empty($approver['id']))
            ->values();

        $approverExternalIds = $workassistApprovers->pluck('id')->map(fn ($id) => (int) $id)->unique()->all();
        $approverEmails = $workassistApprovers->pluck('email')->filter()->unique()->all();

        $approverMappings = AtsUserRecruiterMapping::where('external_platform', 'workassist')
            ->whereIn('external_recruiter_id', $approverExternalIds)
            ->get()
            ->keyBy('external_recruiter_id');

        $approverAtsIds = $approverMappings->pluck('ats_user_id')->filter()->all();
        $approverAtsUsers = User::with('roles')
            ->where('organization_id', 1)
            ->where(function ($query) use ($approverAtsIds, $approverEmails) {
                $query->whereIn('id', $approverAtsIds)
                    ->orWhereIn('email', $approverEmails);
            })
            ->get();

        $approverUsersById = $approverAtsUsers->keyBy('id');
        $approverUsersByEmail = $approverAtsUsers->keyBy(fn ($atsUser) => strtolower((string) $atsUser->email));

        $loginUserId = $user->id;

        $mappedJobs = collect($jobs)->map(function ($job) use (
            $mappingsByExternalJobId,
            $loginUserId,
            $userDepartmentsByUserId,
            $userDataByUserId,
            $atsUserIdByExternalRecruiterId,
            $workassistRecruiterMappingByExternalRecruiterId,
            $isSuperAdmin,
            $approverMappings,
            $approverUsersById,
            $approverUsersByEmail,
            $approvedByFromStatus
        ) {
            $externalJobId = $this->getWorkassistJobIdFromApiJob($job);

            $mapping = $externalJobId
                ? ($mappingsByExternalJobId[(int) $externalJobId] ?? null)
                : null;

            $isAtsPostedJob = $mapping ? true : false;
            $isWorkassistOnlyJob = ! $isAtsPostedJob;

            $createdByAtsUserId = $mapping ? (int) $mapping->published_by : null;

            $isCreatedByLoginUser = $isAtsPostedJob && $createdByAtsUserId === (int) $loginUserId;

            $job['id'] = $mapping ? (int) $mapping->ats_job_id : $externalJobId;
            $job['workassist_job_id'] = $externalJobId;
            $job['ats_job_id'] = $mapping ? (int) $mapping->ats_job_id : null;

            $job['job_source'] = $isAtsPostedJob ? 'ats_posted_workassist_job' : 'workassist_job';
            $job['is_workassist_job'] = $isWorkassistOnlyJob;
            $job['is_ats_posted_job'] = $isAtsPostedJob;
            $job['is_ats_job_only'] = false;

            $job['approved_by'] = $job['approved_by'] ?? null;
            $statusApprover = $externalJobId
                ? data_get($approvedByFromStatus->get((int) $externalJobId), 'approved_by')
                : null;
            if (is_array($statusApprover) && ! empty($statusApprover['profile_image'])) {
                if (! is_array($job['approved_by'])) {
                    $job['approved_by'] = $statusApprover;
                } elseif ((int) ($job['approved_by']['id'] ?? 0) === (int) ($statusApprover['id'] ?? 0)) {
                    $job['approved_by']['profile_image'] = $job['approved_by']['profile_image']
                        ?? $statusApprover['profile_image'];
                }
            }
            if (is_array($job['approved_by'])) {
                $approver = $job['approved_by'];
                $externalApproverId = (int) ($approver['id'] ?? 0);
                $mappedApprover = $approverMappings->get($externalApproverId);
                $atsApprover = $mappedApprover
                    ? $approverUsersById->get((int) $mappedApprover->ats_user_id)
                    : null;
                if (! $atsApprover && ! empty($approver['email'])) {
                    $atsApprover = $approverUsersByEmail->get(strtolower((string) $approver['email']));
                }
                $approverRoles = $atsApprover ? $atsApprover->getRoleNames()->values()->all() : [];
                $job['approved_by']['profile_image'] = $approver['profile_image'] ?? null;
                $job['approved_by']['designation'] = $approverRoles;
            }

            $job['status_change_allowed'] = $isCreatedByLoginUser;
            $job['edit_allowed'] = $isCreatedByLoginUser || $isSuperAdmin;

            $publishedByUserId = $mapping ? (int) $mapping->published_by : null;

            $atsOwnerUserId = $publishedByUserId;

            if (! $atsOwnerUserId && ! empty($job['recruiter']['id'])) {
                $atsOwnerUserId = $atsUserIdByExternalRecruiterId[$job['recruiter']['id']] ?? null;
            }

            if (! $atsOwnerUserId && ! empty($job['recruiter_id'])) {
                $atsOwnerUserId = $atsUserIdByExternalRecruiterId[$job['recruiter_id']] ?? null;
            }

            $job['ats_user'] = $atsOwnerUserId
                ? ($userDataByUserId[$atsOwnerUserId] ?? null)
                : null;

            $job['departments'] = $atsOwnerUserId
                ? ($userDepartmentsByUserId[$atsOwnerUserId] ?? [])
                : [];

            $recruiterMapping = null;

            if (! empty($job['recruiter']['id'])) {
                $recruiterMapping = $workassistRecruiterMappingByExternalRecruiterId[$job['recruiter']['id']] ?? null;
            }

            if (! $recruiterMapping && ! empty($job['recruiter_id'])) {
                $recruiterMapping = $workassistRecruiterMappingByExternalRecruiterId[$job['recruiter_id']] ?? null;
            }

            $job['workassist_mapping'] = $mapping ? [
                'ats_job_id' => (int) $mapping->ats_job_id,
                'external_job_id' => (int) $mapping->external_job_id,
                'external_platform' => $mapping->external_platform,
                'published_by' => $mapping->published_by,
                'external_recruiter_id' => $mapping->external_recruiter_id,
                'sync_status' => $mapping->sync_status,
                'sync_error' => $mapping->sync_error,
                'published_at' => $mapping->published_at,
            ] : ($recruiterMapping ? [
                'ats_user_id' => $recruiterMapping->ats_user_id,
                'external_recruiter_id' => $recruiterMapping->external_recruiter_id,
                'external_platform' => $recruiterMapping->external_platform,
                'external_email' => $recruiterMapping->external_email,
                'external_mobile' => $recruiterMapping->external_mobile,
                'is_active' => $recruiterMapping->is_active,
            ] : null);

            return $job;
        })->values()->toArray();

        $authorizedExternalLookup = array_fill_keys($atsMappedExternalJobIds, true);
        $mappedJobs = collect($mappedJobs)->filter(function ($job) use ($authorizedExternalLookup) {
            return ($job['job_source'] ?? null) === 'ats_posted_workassist_job'
                && isset($authorizedExternalLookup[(int) ($job['workassist_job_id'] ?? 0)]);
        })->values()->all();

        $atsJobs = [];
        $atsOnlyFilteredTotal = 0;

        $atsApprovedByUserIds = JobBasicDetail::query()
            ->whereNotNull('status_changed_by_id')
            ->pluck('status_changed_by_id')
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->toArray();

        $atsApprovedByUsers = User::query()
            ->select('id', 'first_name', 'last_name', 'email', 'mobile_number', 'status', 'avatar')
            ->with('roles')
            ->whereIn('id', $atsApprovedByUserIds)
            ->get()
            ->keyBy('id');

        if ($jobSource !== 'workassist_job') {
            $atsMappingsByJobId = $verifiedMappingQuery()
                ->when(! $isSuperAdmin, function ($query) use ($allowedAtsJobIds) {
                    $query->whereIn('ats_job_id', ! empty($allowedAtsJobIds) ? $allowedAtsJobIds : [-1]);
                })
                ->where('sync_status', 'published')
                ->whereNotNull('external_job_id')
                ->get()
                ->keyBy(function ($mapping) {
                    return (int) $mapping->ats_job_id;
                });

            $mappedAtsJobIds = $atsMappingsByJobId
                ->keys()
                ->map(fn ($id) => (int) $id)
                ->values()
                ->toArray();

            // Personal and overall cards remain independent; status cards respect the recruiter filter.
            // Classify each ATS job once using its published Workassist mapping.
            $publishedAtsIds = $verifiedMappingQuery()
                ->where('sync_status', 'published')
                ->whereNotNull('external_job_id')
                ->whereNotNull('ats_job_id')
                ->select('ats_job_id');

            $ownJobsQuery = JobBasicDetail::query()
                ->where('recruiter_id', $user->id);

            $ownAtsOnlyJobs = (int) (clone $ownJobsQuery)
                ->whereNotIn('id', clone $publishedAtsIds)->count();
            $ownAtsPostedJobs = (int) (clone $ownJobsQuery)
                ->whereIn('id', clone $publishedAtsIds)->count();

            $ownStatusQuery = clone $listingPermissionQuery;
            if ($jobSource === 'ats_jobs_only') {
                $ownStatusQuery->whereNotIn('id', clone $publishedAtsIds);
            } elseif ($jobSource === 'ats_posted_workassist_job') {
                $ownStatusQuery->whereIn('id', clone $publishedAtsIds);
            }

            $ownStatusCounts = (clone $ownStatusQuery)
                ->select('status_id', DB::raw('COUNT(*) as count'))
                ->groupBy('status_id')->pluck('count', 'status_id');

            // Count other owners' jobs only when visible to all or permission-tagged.
            // For normal users reuse the existing listing permission scope.
            $sharedSummaryQuery = JobBasicDetail::query()
                ->where('recruiter_id', '!=', $user->id);
            if (! $isSuperAdmin) {
                $sharedSummaryQuery->whereIn('id', $allowedAtsJobIds);
            } else {
                $sharedSummaryQuery->where(function ($query) use ($user) {
                    $query->where(function ($visibleToAll) use ($user) {
                        $visibleToAll->whereIn('recruiter_id', User::query()
                            ->where('organization_id', 1)->select('id'))
                            ->whereHas('companyDetail', function ($company) {
                                $company->where('visibility_type', 'all');
                            });
                    })->orWhereHas('visibilityUsers', function ($visibility) use ($user) {
                            $visibility->where('users.id', $user->id);
                        })
                        ->orWhereHas('internalRecruiterResponsibilities', function ($responsibility) use ($user) {
                        $responsibility->where('user_id', $user->id)
                            ->where(function ($permissions) {
                                $permissions->where('sourcing', 1)
                                    ->orWhere('job_approval', 1)
                                    ->orWhere('cv_approval', 1);
                            });
                    });
                });
            }

            $combinedSummary = [
                'total_jobs' => (int) $ownStatusCounts->sum(),
                'active_jobs' => (int) ($ownStatusCounts[26] ?? 0),
                'under_review_jobs' => (int) ($ownStatusCounts[25] ?? 0),
                'inactive_jobs' => (int) ($ownStatusCounts[29] ?? 0),
                'expired_jobs' => (int) ($ownStatusCounts[30] ?? 0),
                'draft_jobs' => (int) ($ownStatusCounts[24] ?? 0),
                'rejected_jobs' => (int) ($ownStatusCounts[28] ?? 0),
                'my_draft_jobs' => (int) (clone $ownJobsQuery)->where('status_id', 24)->count(),
                'my_ats_jobs_only' => $ownAtsOnlyJobs,
                'my_ats_posted_workassist_jobs' => $ownAtsPostedJobs,
                'other_recruiters_visibility_all_jobs' => (int) $sharedSummaryQuery->count(),
            ];

            if ($isSuperAdmin) {
                $combinedSummary['overall_ats_jobs'] = (int) JobBasicDetail::query()->count();
                $combinedSummary['overall_ats_posted_workassist_jobs'] = (int) JobBasicDetail::query()
                    ->whereIn('id', clone $publishedAtsIds)->count();
            }

            data_set($responseData, 'data.summary', $combinedSummary);

            $atsJobsQuery = JobBasicDetail::query()
                ->whereIn('id', $listingAtsJobIds);

            if ($jobSource === 'ats_jobs_only') {
                $atsJobsQuery->whereNotIn('id', $mappedAtsJobIds);
            } elseif ($jobSource === 'ats_posted_workassist_job') {
                $atsJobsQuery->whereIn('id', ! empty($mappedAtsJobIds) ? $mappedAtsJobIds : [-1]);
            }

            if ($request->filled('company_search')) {
                $companySearch = trim((string) $request->company_search);
                $atsJobsQuery->whereHas('companyDetail.company', function ($query) use ($companySearch) {
                    $query->where('company_name', 'like', '%' . $companySearch . '%');
                });
            }

            if ($statusId !== null) {
                $atsJobsQuery->where('status_id', $statusId);
            }

            if ($request->filled('status_name')) {
                $atsJobsQuery->whereHas('status', fn ($q) => $q->where('name', $request->status_name));
            }

            if ($request->filled('search')) {
                $search = $request->search;

                if (ctype_digit(trim((string) $search))) {
                    $atsJobsQuery->where('id', (int) $search);
                } else {
                $atsJobsQuery->where(function ($q) use ($search) {
                    $q->where('job_title', 'like', "%{$search}%")
                        ->orWhere('id', $search)
                        ->orWhereHas('jobLocation', function ($location) use ($search) {
                            $location->where('city_name', 'like', "%{$search}%");
                        })
                        ->orWhereHas('primaryResponsibilityDetail.jobType', function ($type) use ($search) {
                            $type->where('name', 'like', "%{$search}%");
                        });
                });
                }
            }

            if ($request->filled('job_title')) {
                $atsJobsQuery->where('job_title', 'like', '%' . $request->job_title . '%');
            }

            if ($request->filled('industry_id')) {
                $atsJobsQuery->where('industry_id', $request->industry_id);
            }
            if ($request->filled('specialization_id')) {
                $atsJobsQuery->where('specialization_id', $request->specialization_id);
            }

            if ($request->filled('location')) {
                $atsJobsQuery->whereHas('jobLocation', function ($q) use ($request) {
                    $location = trim((string) $request->location);
                    $q->where(function ($city) use ($location) {
                        $city->where('city_name', 'like', '%' . $location . '%');
                        if (str_contains($location, '-')) {
                            [$cityName, $stateName] = array_map('trim', explode('-', $location, 2));
                            $city->orWhere(function ($cityState) use ($cityName, $stateName) {
                                $cityState->where('city_name', $cityName)
                                    ->whereHas('state', fn ($state) => $state->where('state_name', $stateName));
                            });
                        }
                    });
                });
            }

            if ($request->filled('job_type')) {
                $atsJobsQuery->whereHas('primaryResponsibilityDetail.jobType', function ($q) use ($request) {
                    $q->where('name', $request->job_type);
                });
            }

            if ($request->filled('job_type_id')) {
                $atsJobsQuery->whereHas('primaryResponsibilityDetail.jobType', function ($q) use ($request) {
                    $q->where('id', $request->job_type_id);
                });
            }



            if ($request->filled('from_date')) {
                $atsJobsQuery->where('job_post_date', '>=', $request->from_date . ' 00:00:00');
            }

            if ($request->filled('to_date')) {
                $atsJobsQuery->where('job_post_date', '<=', $request->to_date . ' 23:59:59');
            }

            if (in_array($jobSource, ['all', 'ats_jobs_only'], true)) {
                $atsOnlyFilteredCountQuery = clone $atsJobsQuery;

                if ($jobSource === 'all' && ! empty($mappedAtsJobIds)) {
                    $atsOnlyFilteredCountQuery->whereNotIn('id', $mappedAtsJobIds);
                }

                $atsOnlyFilteredTotal = (int) $atsOnlyFilteredCountQuery->count();
            }

            switch ($sortBy) {
                case 'old_to_new':
                    $atsJobsQuery->orderBy('job_post_date', 'asc');
                    break;
                case 'a_to_z':
                    $atsJobsQuery->orderBy('job_title', 'asc');
                    break;
                case 'z_to_a':
                    $atsJobsQuery->orderBy('job_title', 'desc');
                    break;
                case 'new_to_old':
                default:
                    $atsJobsQuery->orderByRaw('COALESCE(updated_at, created_at, job_post_date) DESC')
                        ->orderBy('id', 'desc');
                    break;
            }

            $atsJobs = $atsJobsQuery
                ->with([
                    'atsRecruiter',
                    'industry:id,name',
                    'status:id,name',
                    'jobLocation:id,state_id,city_name',
                    'jobLocation.state:id,state_name',
                    'primaryResponsibilityDetail.jobType:id,name',
                    'specialization:id,name',
                    'companyDetail:id,job_basic_detail_id,company_id,primary_hr_contact_id,external_hr_contact_id,visibility_type',
                    'companyDetail.company:id,company_code,company_name,legal_name,industry,status',
                    'companyDetail.primaryHr:id,company_id,full_name,work_email,designation,status,is_primary',
                    'companyDetail.externalHr:id,company_id,full_name,work_email,designation,status,is_primary',
                    'visibilityUsers:id,first_name,last_name,email,mobile_country_code,mobile_number,status',
                    'internalRecruiterResponsibilities:id,job_basic_detail_id,user_id,job_approval,sourcing,cv_approval',
                    'internalRecruiterResponsibilities.user:id,first_name,last_name,email,mobile_country_code,mobile_number,status',
                ])
                ->get()
                ->map(function ($job) use (
                    $atsMappingsByJobId,
                    $userDepartmentsByUserId,
                    $userDataByUserId,
                    $atsApprovedByUsers,
                    $workassistJobsForSync,
                    $approverMappings,
                    $approverUsersById,
                    $approverUsersByEmail,
                    $user,
                    $isSuperAdmin
                ) {
                    $mapping = $atsMappingsByJobId[(int) $job->id] ?? null;
                    $isAtsPostedJob = $mapping && $mapping->external_job_id;

                    $owner = $job->atsRecruiter;
                    $mappedRecruiter = $owner ? [
                        'id' => $owner->id,
                        'name' => trim(($owner->first_name ?? '') . ' ' . ($owner->last_name ?? '')),
                        'profile_image' => $owner->avatar_url ?? null,
                    ] : null;

                    if ($isAtsPostedJob) {
                        $publisherUser = $userDataByUserId[(int) $mapping->published_by] ?? null;
                        $externalRecruiterId = $mapping->external_recruiter_id
                            ? (int) $mapping->external_recruiter_id
                            : null;

                        $mappedRecruiter = [
                            'id' => $externalRecruiterId,
                            'name' => $mappedRecruiter['name']
                                ?? $publisherUser['name']
                                ?? ($externalRecruiterId ? 'Recruiter #' . $externalRecruiterId : null),
                            'profile_image' => $mappedRecruiter['profile_image'] ?? null,
                            'company_name' => null,
                            'company_logo' => null,
                        ];
                    }

                    $approvedBy = null;

                    if (! $isAtsPostedJob && ! empty($job->status_changed_by_id)) {
                        $approvedByUser = $atsApprovedByUsers->get((int) $job->status_changed_by_id);

                        $approvedBy = $approvedByUser
                            ? [
                                'id' => $approvedByUser->id,
                                'name' => trim(
                                    ($approvedByUser->first_name ?? '') . ' ' .
                                    ($approvedByUser->last_name ?? '')
                                ),
                                'email' => $approvedByUser->email ?? null,
                                'mobile_number' => $approvedByUser->mobile_number ?? null,
                                'status' => $approvedByUser->status ?? null,
                                'profile_image' => $approvedByUser->avatar_url ?? null,
                                'designation' => $approvedByUser->getRoleNames()->values()->all(),
                            ]
                            : null;
                    }

                    if ($isAtsPostedJob && $mapping && ! empty($mapping->external_job_id)) {
                        $workassistStatusJob = $workassistJobsForSync->firstWhere(
                            'external_job_id',
                            (int) $mapping->external_job_id
                        );

                        if ($workassistStatusJob) {
                            $approvedBy = $workassistStatusJob['approved_by'] ?? null;
                            if (is_array($approvedBy)) {
                                $externalApproverId = (int) ($approvedBy['id'] ?? 0);
                                $mappedApprover = $approverMappings->get($externalApproverId);
                                $atsApprover = $mappedApprover
                                    ? $approverUsersById->get((int) $mappedApprover->ats_user_id)
                                    : null;
                                if (! $atsApprover && ! empty($approvedBy['email'])) {
                                    $atsApprover = $approverUsersByEmail->get(strtolower((string) $approvedBy['email']));
                                }
                                $roles = $atsApprover ? $atsApprover->getRoleNames()->values()->all() : [];
                                $approvedBy['profile_image'] = $approvedBy['profile_image'] ?? null;
                                $approvedBy['designation'] = $roles;
                            }
                        }
                    }

                    return [
                        'id' => $job->id,
                        'workassist_job_id' => $isAtsPostedJob ? (int) $mapping->external_job_id : null,
                        'ats_job_id' => $job->id,
                        'job_source' => $isAtsPostedJob ? 'ats_posted_workassist_job' : 'ats_jobs_only',
                        'is_workassist_job' => false,
                        'is_ats_posted_job' => (bool) $isAtsPostedJob,
                        'job_title' => $job->job_title,
                        'slug' => $job->slug ?? null,
                        'industry_id' => $job->industry_id ?? null,
                        'specialization_id' => $job->specialization_id ?? null,
                        'industry_name' => $job->industry?->name ?? null,
                        'specialization_name' => $job->specialization?->name ?? null,
                        'recruiter' => $mappedRecruiter,
                        'job_type' => data_get($job, 'primaryResponsibilityDetail.jobType.name'),
                        'locations' => $job->jobLocation->map(fn ($location) => $location->state?->state_name ? $location->city_name . '-' . $location->state->state_name : $location->city_name)->implode(', '),
                        'experience' => null,
                        'applications_count' => 0,
                        'new_applications_count' => 0,
                        'status_id' => $job->status_id,
                        'status_name' => $job->status?->name,
                        'approved_by' => $approvedBy,
                        'change_status' => null,
                        'created_on' => $job->created_at,
                        'job_post_date' => $job->job_post_date ?? null,
                        'updated_at' => $job->getRawOriginal('updated_at'),
                        'publish_language' => $job->publish_language ?? null,
                        'published_language_name' => null,
                        'is_published' => $job->is_published ?? null,
                        'view_count' => $job->view_count ?? 0,
                        'is_ats_job_only' => ! $isAtsPostedJob,
                        'status_change_allowed' => (int) $job->recruiter_id === (int) $user->id,
                        'edit_allowed' => $isSuperAdmin || (int) $job->recruiter_id === (int) $user->id,
                        'ats_user' => $userDataByUserId[$job->recruiter_id] ?? null,
                        'departments' => $userDepartmentsByUserId[$job->recruiter_id] ?? [],
                        'company_module' => $this->formatJobCompanyModule($job),
                        'workassist_mapping' => $mapping ? [
                            'ats_job_id' => (int) $mapping->ats_job_id,
                            'external_job_id' => $mapping->external_job_id ? (int) $mapping->external_job_id : null,
                            'external_platform' => $mapping->external_platform,
                            'published_by' => $mapping->published_by,
                            'external_recruiter_id' => $mapping->external_recruiter_id,
                            'sync_status' => $mapping->sync_status,
                            'sync_error' => $mapping->sync_error,
                            'published_at' => $mapping->published_at,
                        ] : null,
                    ];
                })
                ->values()
                ->toArray();
        }

        $atsJobsByAtsId = collect($atsJobs)->keyBy(function ($job) {
            return (int) ($job['ats_job_id'] ?? $job['id']);
        });

        $mappedJobs = collect($mappedJobs)
            ->map(function ($job) use ($atsJobsByAtsId) {
                $atsJobId = $job['ats_job_id'] ?? null;

                if ($atsJobId && $atsJobsByAtsId->has((int) $atsJobId)) {
                    $atsVersion = $atsJobsByAtsId->get((int) $atsJobId);

                    if (! empty($atsVersion['job_post_date'])) {
                        $job['job_post_date'] = $atsVersion['job_post_date'];
                    }
                    if (! empty($atsVersion['updated_at'])) {
                        $job['updated_at'] = $atsVersion['updated_at'];
                    }
                }

                return $job;
            });

        $alreadyPresentAtsIds = $mappedJobs
            ->pluck('ats_job_id')
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->toArray();

        $atsJobsNotAlreadyPresent = collect($atsJobs)
            ->reject(function ($job) use ($alreadyPresentAtsIds) {
                $atsJobId = (int) ($job['ats_job_id'] ?? $job['id']);
                return in_array($atsJobId, $alreadyPresentAtsIds, true);
            });

        $mappedJobs = $mappedJobs
            ->concat($atsJobsNotAlreadyPresent)
            ->values()
            ->toArray();

        /*
        |--------------------------------------------------------------------------
        | Strict Job Source Validation
        |--------------------------------------------------------------------------
        | ats_posted_workassist_job is valid only when a published ATS job mapping
        | exists with both ats_job_id and external_job_id. A matching numeric job
        | ID in ATS and Workassist alone must never make it an ATS-posted job.
        */
        $mappedJobs = collect($mappedJobs)->filter(fn ($job) => in_array($job['job_source'] ?? null, $jobSource === 'all' ? ['ats_jobs_only', 'ats_posted_workassist_job'] : [$jobSource], true))->values()->all();

        if ($jobSource === 'ats_posted_workassist_job') {
            $mappedJobs = collect($mappedJobs)
                ->filter(function ($job) {
                    $mapping = $job['workassist_mapping'] ?? null;

                    return ($job['job_source'] ?? null) === 'ats_posted_workassist_job'
                        && is_array($mapping)
                        && ! empty($mapping['ats_job_id'])
                        && ! empty($mapping['external_job_id'])
                        && ($mapping['sync_status'] ?? null) === 'published';
                })
                ->values()
                ->toArray();
        }

        $localAtsJobIdsForCompanyModule = collect($mappedJobs)
            ->pluck('ats_job_id')
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->toArray();

        $localAtsJobsForCompanyModule = empty($localAtsJobIdsForCompanyModule)
            ? collect()
            : JobBasicDetail::with([
                'companyDetail:id,job_basic_detail_id,company_id,primary_hr_contact_id,external_hr_contact_id,visibility_type',
                'companyDetail.company:id,company_code,company_name,legal_name,industry,status',
                'companyDetail.primaryHr:id,company_id,full_name,work_email,designation,status,is_primary',
                'companyDetail.externalHr:id,company_id,full_name,work_email,designation,status,is_primary',
                'visibilityUsers:id,first_name,last_name,email,mobile_country_code,mobile_number,status',
                'internalRecruiterResponsibilities:id,job_basic_detail_id,user_id,job_approval,sourcing,cv_approval',
                'internalRecruiterResponsibilities.user:id,first_name,last_name,email,mobile_country_code,mobile_number,status',
            ])
                ->whereIn('id', $localAtsJobIdsForCompanyModule)
                ->get()
                ->keyBy('id');

        $mappedJobs = collect($mappedJobs)->map(function ($job) use ($localAtsJobsForCompanyModule) {
            if (! array_key_exists('company_module', $job)) {
                $localAtsJob = ! empty($job['ats_job_id'])
                    ? ($localAtsJobsForCompanyModule[(int) $job['ats_job_id']] ?? null)
                    : null;

                $job['company_module'] = $localAtsJob
                    ? $this->formatJobCompanyModule($localAtsJob)
                    : null;
            }

            return $job;
        })->values()->toArray();

        if ($selectedDepartmentIds->isNotEmpty()) {
            $mappedJobs = collect($mappedJobs)->filter(function ($job) use ($selectedDepartmentIds) {
                $jobDepartmentIds = collect($job['departments'] ?? [])
                    ->pluck('id')
                    ->map(fn ($id) => (int) $id)
                    ->toArray();

                return count(array_intersect($selectedDepartmentIds->toArray(), $jobDepartmentIds)) > 0;
            })->values()->toArray();
        }

        $masterData['companies'] = $companyMaster
            ->map(fn ($name) => ['id' => $name, 'name' => $name])
            ->values()
            ->toArray();

        if ($request->filled('company_search')) {
            $companySearch = trim((string) $request->company_search);
            $mappedJobs = collect($mappedJobs)->filter(function ($job) use ($companySearch) {
                $companyName = data_get($job, 'company_module.company.name')
                    ?? data_get($job, 'company_module.company.company_name')
                    ?? data_get($job, 'company_module.company_name')
                    ?? data_get($job, 'company_name')
                    ?? data_get($job, 'recruiter.company_name');

                return is_string($companyName) && stripos($companyName, $companySearch) !== false;
            })->values()->toArray();
        }

        $mappedJobs = collect($mappedJobs);

        switch ($sortBy) {
            case 'old_to_new':
                $mappedJobs = $mappedJobs->sortBy(fn ($job) => $this->getJobPostDateTimestamp($job))->values();
                break;
            case 'a_to_z':
                $mappedJobs = $mappedJobs->sortBy(fn ($job) => strtolower($job['job_title'] ?? ''))->values();
                break;
            case 'z_to_a':
                $mappedJobs = $mappedJobs->sortByDesc(fn ($job) => strtolower($job['job_title'] ?? ''))->values();
                break;
            case 'new_to_old':
            default:
                $mappedJobs = $mappedJobs->sortByDesc(fn ($job) => [$this->getJobPostDateTimestamp($job), (int) ($job['ats_job_id'] ?? $job['id'])])->values();
                break;
        }

        // Count the complete authorized, filtered and deduplicated ATS result.
        $mappedJobs = $mappedJobs->unique(fn ($job) => (int) ($job['ats_job_id'] ?? $job['id']))->values();
        $finalTotal = $mappedJobs->count();
        $mappedJobs = $mappedJobs->forPage($page, $perPage)->values()->all();

        /*
        |--------------------------------------------------------------------------
        | Final Page Record Limit
        |--------------------------------------------------------------------------
        | Keep the existing pagination response exactly the same, but make sure
        | the last page never returns more rows than the remaining total records.
        | Example: total 39, per_page 10, page 4 => only 9 records.
        */
        $remainingPageRecords = max(
            0,
            $finalTotal - (($page - 1) * $perPage)
        );

        $currentPageRecordLimit = min(
            $perPage,
            $remainingPageRecords
        );

        $mappedJobs = collect($mappedJobs)
            ->take($currentPageRecordLimit)
            ->values()
            ->toArray();

        // Enrich only the final page; counts and filters are already resolved.
        $allJobKeys = collect($mappedJobs)->map(function ($job) {
            return [
                'job_source' => $job['job_source'] ?? null,
                'job_id' => $job['job_source'] === 'workassist_job'
                    ? null
                    : ($job['ats_job_id'] ?? $job['id'] ?? null),
                'external_job_id' => $job['job_source'] === 'workassist_job'
                    ? ($job['workassist_job_id'] ?? $job['id'] ?? null)
                    : null,
            ];
        });

        $pipelineMappings = JobPipelineMapping::with([
                'pipeline:id,name,description,is_default,status',
                'pipeline.stages:id,pipeline_id,name,slug,status'
            ])
            ->where('status', 'active')
            ->where(function ($q) use ($allJobKeys) {
                $q->whereRaw('1 = 0');
                foreach ($allJobKeys as $jobKey) {
                    if ($jobKey['job_source'] === 'workassist_job') {
                        $q->orWhere(function ($sub) use ($jobKey) {
                            $sub->where('job_source', 'workassist_job')
                                ->where('external_job_id', $jobKey['external_job_id']);
                        });
                    } else {
                        $q->orWhere(function ($sub) use ($jobKey) {
                            $sub->where('job_source', $jobKey['job_source'])
                                ->where('job_id', $jobKey['job_id']);
                        });
                    }
                }
            })
            ->get();

        $candidateCounts = CandidatePipelineMapping::select(
                'job_source',
                'job_id',
                'external_job_id',
                DB::raw('COUNT(*) as total_candidates')
            )
            ->where('status', 'active')
            ->where(function ($q) use ($allJobKeys) {
                $q->whereRaw('1 = 0');
                foreach ($allJobKeys as $jobKey) {
                    $q->orWhere(function ($sub) use ($jobKey) {
                        $sub->where('job_source', $jobKey['job_source']);
                        if ($jobKey['job_source'] === 'workassist_job') {
                            $sub->where('external_job_id', $jobKey['external_job_id']);
                        } else {
                            $sub->where('job_id', $jobKey['job_id']);
                        }
                    });
                }
            })
            ->groupBy('job_source', 'job_id', 'external_job_id')
            ->get();

        $mappedJobs = collect($mappedJobs)->map(function ($job) use ($pipelineMappings, $candidateCounts) {
            $jobSource = $job['job_source'] ?? null;

            $jobId = $jobSource === 'workassist_job'
                ? null
                : ($job['ats_job_id'] ?? $job['id'] ?? null);

            $externalJobId = $jobSource === 'workassist_job'
                ? ($job['workassist_job_id'] ?? $job['id'] ?? null)
                : null;

            $pipelineMapping = $pipelineMappings->first(function ($mapping) use ($jobSource, $jobId, $externalJobId) {
                if ($jobSource === 'workassist_job') {
                    return $mapping->job_source === 'workassist_job'
                        && (int) $mapping->external_job_id === (int) $externalJobId;
                }

                return $mapping->job_source === $jobSource
                    && (int) $mapping->job_id === (int) $jobId;
            });

            $candidateCount = $candidateCounts->first(function ($row) use ($jobSource, $jobId, $externalJobId) {
                if ($jobSource === 'workassist_job') {
                    return $row->job_source === 'workassist_job'
                        && (int) $row->external_job_id === (int) $externalJobId;
                }

                return $row->job_source === $jobSource
                    && (int) $row->job_id === (int) $jobId;
            });

            $job['is_pipeline_aligned'] = $pipelineMapping ? true : false;

            $job['pipeline_details'] = $pipelineMapping ? [
                'mapping_id' => $pipelineMapping->id,
                'pipeline_id' => $pipelineMapping->pipeline_id,
                'pipeline_name' => $pipelineMapping->pipeline?->name,
                'pipeline_status' => $pipelineMapping->pipeline?->status,
                'stages_count' => $pipelineMapping->pipeline
                    ? $pipelineMapping->pipeline->stages->where('status', 'active')->count()
                    : 0,
                'candidates_count' => (int) ($candidateCount->total_candidates ?? 0),
            ] : null;

            return $job;
        })->values()->toArray();

        // Trim only unused display fields; preserve all existing boolean flags.
        $mappedJobs = collect($mappedJobs)->map(function ($job) {
            $job['company_name'] = data_get($job, 'company_module.company.name')
                    ?? data_get($job, 'company_module.company.company_name')
                ?? data_get($job, 'company_module.company_name')
                ?? data_get($job, 'company_name')
                ?? data_get($job, 'recruiter.company_name');

            $fields = [
                'id', 'ats_job_id', 'workassist_job_id', 'job_source',
                'job_title', 'slug', 'industry_id', 'industry_name', 'specialization_id', 'specialization_name', 'recruiter_id', 'recruiter',
                'locations', 'location', 'experience', 'applications_count',
                'is_pipeline_aligned', 'pipeline_details',
                'status_id', 'status_name', 'change_status',
                'status_change_allowed', 'edit_allowed', 'approved_by',
                'created_on', 'created_at', 'job_post_date',
                'job_type', 'job_type_id', 'department_ids',
                'company_name', 'company_module',
            ];

            // Never drop any existing true/false flag, regardless of its name.
            foreach ($job as $key => $value) {
                if (is_bool($value)) {
                    $fields[] = $key;
                }
            }

            $result = array_intersect_key($job, array_flip($fields));

            if (isset($result['recruiter']) && is_array($result['recruiter'])) {
                $result['recruiter'] = array_filter(
                    $result['recruiter'],
                    fn ($value, $key) => in_array($key, ['id', 'name', 'first_name', 'last_name', 'profile_image'], true) || is_bool($value),
                    ARRAY_FILTER_USE_BOTH
                );
            }

            if (isset($result['approved_by']) && is_array($result['approved_by'])) {
                $result['approved_by'] = array_filter(
                    $result['approved_by'],
                    fn ($value, $key) => in_array($key, ['id', 'name', 'first_name', 'last_name', 'profile_image', 'designation'], true) || is_bool($value),
                    ARRAY_FILTER_USE_BOTH
                );
            }

            if (isset($result['pipeline_details']) && is_array($result['pipeline_details'])) {
                $result['pipeline_details'] = array_filter(
                    $result['pipeline_details'],
                    fn ($value, $key) => in_array($key, ['mapping_id', 'pipeline_id', 'pipeline_name'], true) || is_bool($value),
                    ARRAY_FILTER_USE_BOTH
                );
            }

            return $result;
        })->values()->toArray();
        // START: APPROVAL QUERY SECTION

$queryJobIds = collect($mappedJobs)
    ->filter(function ($job) {
        return in_array(
            $job['job_source'] ?? null,
            [
                'ats_jobs_only',
                'ats_posted_workassist_job',
            ],
            true
        );
    })
    ->pluck('ats_job_id')
    ->filter()
    ->map(fn ($id) => (int) $id)
    ->unique()
    ->values()
    ->all();

$queryFlagsByJobId = app(
    \App\Services\Approvals\ApprovalQueryService::class
)->listQueryFlags(
    $user,
    'job',
    $queryJobIds
);

$mappedJobs = collect($mappedJobs)
    ->map(function ($job) use ($queryFlagsByJobId) {

        $atsJobId = (int) (
            $job['ats_job_id'] ?? 0
        );

        $job['query'] = in_array(
            $job['job_source'] ?? null,
            [
                'ats_jobs_only',
                'ats_posted_workassist_job',
            ],
            true
        )
            ? ($queryFlagsByJobId[$atsJobId] ?? null)
            : null;

        return $job;
    })
    ->values()
    ->all();

// END: APPROVAL QUERY SECTION

        $pagination = new \Illuminate\Pagination\LengthAwarePaginator(
            $mappedJobs, $finalTotal, $perPage, $page,
            ['path' => $request->url(), 'query' => $request->except('page')]
        );
        data_set($responseData, 'data.jobs', $pagination->toArray());
        data_set($responseData, 'data.jobs.data', $mappedJobs);
        data_set($responseData, 'data.jobs.current_page', $page);
        data_set($responseData, 'data.jobs.per_page', $perPage);
        data_set($responseData, 'data.jobs.total', $finalTotal);
        data_set($responseData, 'data.jobs.last_page', max((int) ceil($finalTotal / $perPage), 1));
        data_set($responseData, 'data.jobs.from', count($mappedJobs) > 0 ? (($page - 1) * $perPage) + 1 : null);
        data_set($responseData, 'data.jobs.to', count($mappedJobs) > 0 ? (($page - 1) * $perPage) + count($mappedJobs) : null);
        data_set($responseData, 'data.master_data', $masterData);
        data_forget($responseData, 'data.filters');

        return response()->json($responseData, 200);

        } else {
            return response()->json(
                data_res(422, 'Invalid or missing job source.', null),
                422
            );
        }

    } catch (Exception $e) {
        Log::error('ATS job list Workassist API error: ' . $e->getMessage(), [
            'line' => $e->getLine(),
            'file' => $e->getFile(),
        ]);

        return response()->json(
            data_res(500, Config::get('api_messages.went_wrong'), null),
            500
        );
    }
}

private function formatJobCompanyModule($job): ?array
{
    $companyDetail = $job->companyDetail;

    if (! $companyDetail) {
        return null;
    }

    return [
        'company' => $companyDetail->company ? [
            'id' => $companyDetail->company->id,
            'company_code' => $companyDetail->company->company_code,
            'name' => $companyDetail->company->company_name,
            'legal_name' => $companyDetail->company->legal_name,
            'industry' => $companyDetail->company->industry,
            'status' => $companyDetail->company->status,
        ] : null,
        'primary_hr' => $companyDetail->primaryHr ? [
            'id' => $companyDetail->primaryHr->id,
            'name' => $companyDetail->primaryHr->full_name,
            'work_email' => $companyDetail->primaryHr->work_email,
            'designation' => $companyDetail->primaryHr->designation,
            'status' => $companyDetail->primaryHr->status,
            'is_primary' => (bool) $companyDetail->primaryHr->is_primary,
        ] : null,
        'external_hr' => $companyDetail->externalHr ? [
            'id' => $companyDetail->externalHr->id,
            'name' => $companyDetail->externalHr->full_name,
            'work_email' => $companyDetail->externalHr->work_email,
            'designation' => $companyDetail->externalHr->designation,
            'status' => $companyDetail->externalHr->status,
            'is_primary' => (bool) $companyDetail->externalHr->is_primary,
        ] : null,
        'visibility_type' => $companyDetail->visibility_type,
        'visibility_user_ids' => $companyDetail->visibility_type === 'selected'
            ? $job->visibilityUsers->pluck('id')->map(fn ($userId) => (int) $userId)->values()
            : collect([]),
        'visibility_users' => $companyDetail->visibility_type === 'selected'
            ? $job->visibilityUsers->map(function ($visibilityUser) {
                return [
                    'id' => $visibilityUser->id,
                    'name' => trim(($visibilityUser->first_name ?? '') . ' ' . ($visibilityUser->last_name ?? '')),
                    'email' => $visibilityUser->email,
                    'mobile_number' => trim(($visibilityUser->mobile_country_code ?? '') . ' ' . ($visibilityUser->mobile_number ?? '')),
                    'status' => $visibilityUser->status,
                ];
            })->values()
            : collect([]),
        'internal_recruiter_responsibilities' => $job->internalRecruiterResponsibilities->map(function ($responsibility) {
            return [
                'id' => $responsibility->id,
                'user_id' => $responsibility->user_id,
                'user' => $responsibility->user ? [
                    'id' => $responsibility->user->id,
                    'name' => trim(($responsibility->user->first_name ?? '') . ' ' . ($responsibility->user->last_name ?? '')),
                    'email' => $responsibility->user->email,
                    'mobile_number' => trim(($responsibility->user->mobile_country_code ?? '') . ' ' . ($responsibility->user->mobile_number ?? '')),
                    'status' => $responsibility->user->status,
                ] : null,
                'job_approval' => (bool) $responsibility->job_approval,
                'sourcing' => (bool) $responsibility->sourcing,
                'cv_approval' => (bool) $responsibility->cv_approval,
            ];
        })->values(),
    ];
}


private function getJobPostDateTimestamp(array $job): int
{
    $date = $job['job_post_date'] ?? null;

    if (! $date) {
        return 0;
    }

    try {
        return Carbon::parse($date)->timestamp;
    } catch (Exception $e) {
        return 0;
    }
}

private function atsWorkassistJobMappingQuery()
{
    return AtsJobMapping::query()
        ->whereIn(DB::raw('LOWER(TRIM(external_platform))'), [
            'workassist',
            'workasssit',
        ]);
}

private function getWorkassistJobIdFromApiJob(array $job): ?int
{
    $externalJobId = $job['workassist_job_id']
        ?? $job['external_job_id']
        ?? $job['id']
        ?? null;

    return $externalJobId ? (int) $externalJobId : null;
}

private function getAtsWorkassistMappingsByExternalJobId(array $externalJobIds)
{
    $externalJobIds = collect($externalJobIds)
        ->filter()
        ->map(fn ($id) => (int) $id)
        ->unique()
        ->values()
        ->toArray();

    if (empty($externalJobIds)) {
        return collect();
    }

    return $this->atsWorkassistJobMappingQuery()
        ->whereIn('external_job_id', $externalJobIds)
        ->where('sync_status', 'published')
        ->whereNotNull('external_job_id')
        ->get()
        ->keyBy(function ($mapping) {
            return (int) $mapping->external_job_id;
        });
}


// public function job_preview(Request $request, $id)
// {
//     try {
//         $user = $request->user();
//         $isSuperAdmin = $user->hasRole('super-admin');
//         $jobSource = $request->input('job_source');
//         $visibleUserIds = $isSuperAdmin
//             ? User::where('organization_id', $user->organization_id)->pluck('id')->all()
//             : [(int) $user->id];

//         $externalRecruiterIds = AtsUserRecruiterMapping::whereIn('ats_user_id', $visibleUserIds)
//             ->where('organization_id', $user->organization_id)
//             ->where('external_platform', 'workassist')
//             ->where('is_active', true)
//             ->pluck('external_recruiter_id')->filter()->unique()->values()->all();

//         // Resolve the earliest recorded successful approval without changing current status.
//         $applyFirstApproval = function (array &$data, int $atsJobId): void {
//             $events = \App\Models\Audit\AtsAuditLog::query()
//                 ->where('module', 'job_approvals')
//                 ->where('entity_type', 'job_approval')
//                 ->where('entity_id', $atsJobId)
//                 ->get()->flatMap(fn ($log) => $log->activity_logs ?? []);

//             $first = $events->filter(fn ($event) =>
//                 in_array((int) data_get($event, 'data.changed_fields.status_id.new'), [26, 31], true)
//                 && in_array(data_get($event, 'data.approval.action'), ['Active', 'Approved'], true)
//                 && ! empty($event['ats_user_id']) && ! empty($event['datetime'])
//             )->sortBy('datetime')->first();

//             if (! $first || ! is_array($data['approval_details'] ?? null)) {
//                 return;
//             }

//             $reviewer = User::find($first['ats_user_id']);
//             $name = $first['actor_name'] ?? null;
//             $date = $first['datetime'];
//             $person = [
//                 'id' => (int) $first['ats_user_id'],
//                 'name' => $name,
//                 'designation' => $reviewer ? $reviewer->getRoleNames()->values()->all() : [],
//                 'profile_image' => $reviewer?->avatar_url,
//                 'initials' => collect(preg_split('/\s+/', trim((string) $name)))
//                     ->filter()->take(2)->map(fn ($part) => mb_strtoupper(mb_substr($part, 0, 1)))->implode('') ?: null,
//             ];
//             $data['approval_details']['approved_by'] = array_replace($data['approval_details']['approved_by'] ?? [], $person);
//             $data['approval_details']['decision_date'] = $date;
//             $data['approval_details']['decision_date_display'] = Carbon::parse($date)->format('d M Y, h:i A');
//             $data['approval_details']['status'] = 'Approved';
//             $data['approved_by'] = array_replace(is_array($data['approved_by'] ?? null) ? $data['approved_by'] : [], $person, [
//                 'email' => $reviewer?->email,
//                 'mobile_number' => $reviewer?->mobile_number,
//             ]);
//         };

//         $atsJob = null;
//         $mapping = null;
//         $deny = fn () => response()->json(data_res(404, 'Job not found', null), 404);
//         $publishedMappings = fn () => $this->atsWorkassistJobMappingQuery()
//             ->where('sync_status', 'published')->whereNotNull('external_job_id');

//         // ATS list IDs are local IDs. Explicit Workassist source uses external IDs.
//         if ($jobSource !== 'workassist_job') {
//             $localJob = JobBasicDetail::where('id', $id)->first();
//             if ($localJob) {
//                 $atsJob = JobBasicDetail::where('id', $localJob->id)
//                     ->when(! $isSuperAdmin, function ($query) use ($user) {
//                         $query->where(function ($scope) use ($user) {
//                             $scope->where('recruiter_id', $user->id)
//                                 ->orWhere(function ($all) {
//                                     $all->whereIn('recruiter_id', User::where('organization_id', 1)->select('id'))
//                                         ->whereHas('companyDetail', fn ($company) => $company->where('visibility_type', 'all'));
//                                 })
//                                 ->orWhereHas('visibilityUsers', fn ($visibility) => $visibility->where('users.id', $user->id))
//                                 ->orWhereHas('internalRecruiterResponsibilities', function ($responsibility) use ($user) {
//                                     $responsibility->where('user_id', $user->id)
//                                         ->where(function ($permissions) {
//                                             $permissions->where('job_approval', 1)
//                                                 ->orWhere('sourcing', 1)->orWhere('cv_approval', 1);
//                                         });
//                                 });
//                         });
//                     })->first();
//                 if (! $atsJob) {
//                     return $deny();
//                 }
//                 $mapping = $publishedMappings()->where('ats_job_id', $atsJob->id)->first();
//                 if (($jobSource === 'ats_jobs_only' && $mapping)
//                     || ($jobSource === 'ats_posted_workassist_job' && ! $mapping)) {
//                     return $deny();
//                 }
//             } elseif (in_array($jobSource, ['ats_jobs_only', 'ats_posted_workassist_job'], true)) {
//                 return $deny();
//             }
//         }

//         if ($mapping) {
//             // Only an already-authorized ATS job can grant its mapped recruiter scope.
//             $externalRecruiterIds = $mapping->external_recruiter_id
//                 ? [(int) $mapping->external_recruiter_id]
//                 : AtsUserRecruiterMapping::where('ats_user_id', $atsJob->recruiter_id)
//                     ->where('external_platform', 'workassist')->where('is_active', true)
//                     ->pluck('external_recruiter_id')->filter()->unique()->values()->all();
//         } elseif (! $atsJob && $publishedMappings()->where('external_job_id', $id)->exists()) {
//             // Never treat a mapped ATS job as a pure Workassist job.
//             return $deny();
//         }

//         // Workassist treats an empty recruiter scope as unrestricted.
//         $externalRecruiterIds = $externalRecruiterIds ?: [-1];

//         /*
//         |--------------------------------------------------------------------------
//         | ATS Job Only
//         |--------------------------------------------------------------------------
//         */

//         if ($atsJob) {
//             $job = JobBasicDetail::with([
//                 'jobLocation:id,country_id,state_id,city_name',
//                 'jobLocation.state:id,state_name',
//                 'preferredSkill:id,type,name,short_code',

//                 'workLevel:id,work_level_competency_id,job_basic_detail_id',
//                 'workLevel.workLevelCompetency:id,name',

//                 'coreCompetency:id,name,slug',
//                 'leadershipCompetency:id,name,slug',
//                 'roleSpecific:id,role_specific,job_basic_detail_id',

//                 'primaryResponsibilityDetail:id,job_basic_detail_id,does_reveal_company_name,display_company_name,primary_responsibilty,job_description,internship_type,internship_duration',

//                 'primaryResponsibilityDetail.preferredShift:id,type,name,short_code',
//                 'primaryResponsibilityDetail.jobType:id,type,name,short_code',
//                 'primaryResponsibilityDetail.WorkPlaceType:id,type,name,short_code',
//                 'primaryResponsibilityDetail.preferredGender:id,type,name,short_code',

//                 'primaryResponsibilityDetail.screeningQuestions:id,primary_responsibility_detail_id,master_question_id,question,is_mandate,type',
//                 'primaryResponsibilityDetail.screeningQuestions.options:id,job_screening_question_id,option',

//                 'status:id,name',
//                 'industry:id,name',
//                 'functionalArea:id,name',
//                 'specialization:id,name',

//                 /*
//                 |--------------------------------------------------------------------------
//                 | Company Module
//                 |--------------------------------------------------------------------------
//                 */

//                 'companyDetail:id,job_basic_detail_id,company_id,primary_hr_contact_id,external_hr_contact_id,visibility_type',

//                 'companyDetail.company:id,company_code,company_name,legal_name,industry,status',

//                 'companyDetail.primaryHr:id,company_id,full_name,work_email,designation,status,is_primary',

//                 'companyDetail.externalHr:id,company_id,full_name,work_email,designation,status,is_primary',

//                 'visibilityUsers:id,first_name,last_name,email,mobile_country_code,mobile_number,status',

//                 'internalRecruiterResponsibilities:id,job_basic_detail_id,user_id,job_approval,sourcing,cv_approval',

//                 'internalRecruiterResponsibilities.user:id,first_name,last_name,email,mobile_country_code,mobile_number,status',
//             ])
//                 ->where('id', $atsJob->id)
//                 ->first();

//             if (! $job) {
//                 return response()->json(
//                     data_res(
//                         404,
//                         'Job not found',
//                         null
//                     ),
//                     404
//                 );
//             }

//         // Format only existing city_name values; preserve the jobLocation response structure.
//         $job->jobLocation->each(function ($location) {
//             $stateName = $location->state?->state_name;
//             if ($stateName) {
//                 $location->city_name = $location->city_name . '-' . $stateName;
//             }
//             $location->unsetRelation('state');
//         });

//             $createdByUser = User::select(
//                     'id',
//                     'first_name',
//                     'last_name',
//                     'email',
//                     'mobile_country_code',
//                     'mobile_number',
//                     'avatar'
//                 )
//                 ->where(
//                     'id',
//                     $job->recruiter_id
//                 )
//                 ->first();

//             $approvedBy = null;

//             if (! empty($job->status_changed_by_id)) {
//                 $approvedByUser = User::select(
//                         'id',
//                         'first_name',
//                         'last_name',
//                         'email',
//                         'mobile_number'
//                     )
//                     ->where(
//                         'id',
//                         $job->status_changed_by_id
//                     )
//                     ->first();

//                 $approvedBy = $approvedByUser
//                     ? [
//                         'id' => $approvedByUser->id,
//                         'name' => trim(
//                             ($approvedByUser->first_name ?? '') . ' ' .
//                             ($approvedByUser->last_name ?? '')
//                         ),
//                         'email' => $approvedByUser->email ?? null,
//                         'mobile_number' => $approvedByUser->mobile_number ?? null,
//                     ]
//                     : null;
//             }

//             $jobData = $job->toArray();
//             // ATS-only preview: resolve names from local ATS data without changing other job sources.
//             $jobData['industry_name'] = $job->industry?->name ?? null;
//             $jobData['functional_area_name'] = $job->functionalArea?->name ?? null;

//             $jobData['specialization_id'] = $job->specialization_id ?? null;
//             $jobData['specialization_name'] = method_exists($job, 'specialization') ? $job->specialization?->name : null;

//             /*
//             |--------------------------------------------------------------------------
//             | ATS-only: Workassist-compatible preview fields (local ATS data only)
//             | Existing ATS keys/relations and Workassist preview flow remain unchanged.
//             |--------------------------------------------------------------------------
//             */
//             $primary = $job->primaryResponsibilityDetail;
//             $jobData['functional_area'] = $job->functionalArea?->name ?? null;
//             $jobData['display_company_name'] = $primary?->display_company_name;
//             $jobData['does_reveal_company_name'] = $primary?->does_reveal_company_name;
//             $jobData['company_name'] = $job->companyDetail?->company?->company_name
//                 ?? $primary?->display_company_name;
//             $jobData['company_logo'] = '';
//             $jobData['website_url'] = '';
//             $jobData['job_description'] = $primary?->job_description;
//             $jobData['primary_responsibilty'] = $primary?->primary_responsibilty;
//             $jobData['job_location'] = $job->jobLocation->pluck('city_name')->values()->all();
//             $jobData['preferred_skills'] = $job->preferredSkill->pluck('name')->values()->all();
//             $jobData['job_type'] = $primary?->jobType?->pluck('name')->implode(', ') ?: null;
//             $jobData['preferred_shift'] = $primary?->preferredShift?->pluck('name')->values()->all() ?? [];
//             $jobData['work_place'] = $primary?->WorkPlaceType?->pluck('name')->values()->all() ?? [];
//             $jobData['preferred_gender'] = $primary?->preferredGender?->pluck('name')->values()->all() ?? [];
//             $jobData['internship_type'] = $primary?->internship_type;
//             $jobData['internship_duration'] = $primary?->internship_duration;
//             $jobData['work_level_competency_name'] = $job->workLevel?->workLevelCompetency?->name;
//             $jobData['core_competencies'] = $job->coreCompetency->map(fn ($item) => [
//                 'id' => $item->pivot?->id,
//                 'job_basic_detail_id' => $job->id,
//                 'core_competency_id' => $item->id,
//                 'core_competency' => ['id' => $item->id, 'name' => $item->name],
//             ])->values()->all();
//             $jobData['job_leadership'] = $job->leadershipCompetency->map(fn ($item) => [
//                 'id' => $item->pivot?->id,
//                 'job_basic_detail_id' => $job->id,
//                 'leadership_competency_id' => $item->id,
//                 'leadership' => ['id' => $item->id, 'name' => $item->name],
//             ])->values()->all();
//             $jobData['job_role_specific'] = $job->roleSpecific->toArray();
//             $jobData['educational_qualification'] = DB::table('ats_master_entities')
//                 ->where('id', $job->educational_qualification_id)
//                 ->value('name');
//             $jobData['ctc_type_name'] = (int) $job->ctc_type === 1 ? 'Fixed'
//                 : ((int) $job->ctc_type === 2 ? 'Range' : null);
//             $jobData['ctc_text'] = (int) $job->ctc_type === 1
//                 ? ($job->fixed_ctc !== null ? 'INR ' . number_format((float) $job->fixed_ctc) : null)
//                 : (($job->min_ctc !== null && $job->max_ctc !== null)
//                     ? 'INR ' . number_format((float) $job->min_ctc) . ' - INR ' . number_format((float) $job->max_ctc)
//                     : null);
//             // ATS-only experience: resolve range master IDs to display values.
//             $experienceMasters = DB::table('ats_master_range_entities')
//                 ->whereIn('id', array_values(array_filter([
//                     $job->min_experience_id,
//                     $job->max_experience_id,
//                 ])))
//                 ->get()
//                 ->keyBy('id');

//             // ATS range master stores experience boundaries in min and max.
//             $minMaster = $experienceMasters->get($job->min_experience_id);
//             $maxMaster = $experienceMasters->get($job->max_experience_id);
//             $minExperience = $minMaster !== null ? $minMaster->min : null;
//             $maxExperience = $maxMaster !== null ? $maxMaster->max : null;
//             $jobData['min_experience'] = $minExperience !== null ? (int) $minExperience : null;
//             $jobData['max_experience'] = $maxExperience !== null ? (int) $maxExperience : null;
//             $jobData['experience'] = $minExperience !== null && $maxExperience !== null
//                 ? $jobData['min_experience'] . ' - ' . $jobData['max_experience'] . ' Years'
//                 : null;
//             $jobData['status_name'] = $job->status?->name;
//             // ATS-only hiring manager uses the local ATS recruiter record.
//             $recruiterName = $createdByUser
//                 ? trim(($createdByUser->first_name ?? '') . ' ' . ($createdByUser->last_name ?? ''))
//                 : null;
//             $jobData['recruiter_name'] = $recruiterName ?: null;
//             $jobData['recruiter'] = $createdByUser ? [
//                 'id' => $createdByUser->id,
//                 'name' => $recruiterName,
//                 'first_name' => $createdByUser->first_name,
//                 'last_name' => $createdByUser->last_name,
//                 'profile_image' => $createdByUser->avatar_url ?? null,
//             ] : null;
//             $jobData['questions'] = $primary?->screeningQuestions?->toArray() ?? [];
//             $jobData['quiz_job_tagged'] = [];
//             if ($mapping) {
//                 $jobData['industry_other'] = '';
//                 $jobData['skills_other'] = [];
//                 $jobData['qualification_other'] = '';
//                 $jobData['first_name'] = $createdByUser?->first_name ?? '';
//                 $jobData['middle_name'] = '';
//                 $jobData['last_name'] = $createdByUser?->last_name ?? '';
//                 $jobData['recruiter_role'] = $createdByUser?->getRoleNames()->implode(', ') ?? '';
//                 $jobData['recruiter_company'] = '';
//                 $jobData['about_recruiter'] = '';
//                 $jobData['profile_image'] = $createdByUser?->avatar_url;
//                 $jobData['published_language_name'] = $jobData['published_language_name'] ?? '';
//                 $jobData['remark'] = null;
//                 if ($jobData['recruiter']) {
//                     $jobData['recruiter'] += [
//                         'middle_name' => '',
//                         'role' => $jobData['recruiter_role'],
//                         'company_name' => '',
//                         'company_logo' => '',
//                         'website_url' => '',
//                         'about_recruiter' => '',
//                     ];
//                 }
//             }



//             /*
//             |--------------------------------------------------------------------------
//             | Existing Response
//             |--------------------------------------------------------------------------
//             */

//             $jobData['id'] = $job->id;
//             $jobData['ats_job_id'] = $job->id;
//             $jobData['workassist_job_id'] = $mapping?->external_job_id;
//             $jobData['job_source'] = $mapping ? 'ats_posted_workassist_job' : 'ats_jobs_only';

//             /*
//             |--------------------------------------------------------------------------
//             | Pipeline ID From Job Pipeline Mapping
//             |--------------------------------------------------------------------------
//             */

//             $jobData['pipeline_id'] =
//                 JobPipelineMapping::query()
//                     ->where(
//                         'job_source',
//                         $jobData['job_source']
//                     )
//                     ->where(
//                         'job_id',
//                         $job->id
//                     )
//                     ->value('pipeline_id');

//             $jobData['is_workassist_job'] = false;
//             $jobData['is_ats_posted_job'] = (bool) $mapping;
//             $jobData['workassist_mapping'] = $mapping ? [
//                 'ats_job_id' => $mapping->ats_job_id,
//                 'external_job_id' => $mapping->external_job_id,
//                 'external_platform' => $mapping->external_platform,
//                 'published_by' => $mapping->published_by,
//                 'external_recruiter_id' => $mapping->external_recruiter_id,
//                 'sync_status' => $mapping->sync_status,
//                 'sync_error' => $mapping->sync_error,
//                 'published_at' => $mapping->published_at,
//             ] : null;

//             $jobData['created_by_user'] =
//                 $this->formatAtsCreatedByUser(
//                     $mapping ? User::find($mapping->published_by) : $createdByUser
//                 );

//             $jobData['approved_by'] =
//                 $approvedBy;

//             // Additive approval details for the Job Preview card.
//             $approvalName = data_get($approvedBy, 'name');
//             $approvalInitials = collect(preg_split('/\s+/', trim((string) $approvalName)))
//                 ->filter()->take(2)->map(fn ($part) => mb_strtoupper(mb_substr($part, 0, 1)))->implode('');
//             $approvalDecisionDate = (int) $job->status_id === 26
//                 ? ($job->approved_date ?? null)
//                 : ((int) $job->status_id === 28 ? ($job->rejected_date ?? null) : null);
//             $approvalStatus = (int) $job->status_id === 26 ? 'Approved'
//                 : ((int) $job->status_id === 28 ? 'Rejected' : 'Pending');
//             $approvalReviewer = ! empty($approvedBy)
//                 ? User::find(data_get($approvedBy, 'id')) : null;
//             $jobData['approval_details'] = [
//                 'status' => $approvalStatus,
//                 'approved_by' => [
//                     'id' => data_get($approvedBy, 'id'),
//                     'name' => $approvalName,
//                     'designation' => $approvalReviewer ? $approvalReviewer->getRoleNames()->values()->all() : [],
//                     'profile_image' => $approvalReviewer?->avatar_url ?? null,
//                     'initials' => $approvalInitials ?: null,
//                 ],
//                 'decision_date' => $approvalDecisionDate,
//                 'decision_date_display' => $approvalDecisionDate
//                     ? \Carbon\Carbon::parse($approvalDecisionDate)->format('d M Y, h:i A') : null,
//                 'requested_by' => $createdByUser
//                     ? trim(($createdByUser->first_name ?? '') . ' ' . ($createdByUser->last_name ?? ''))
//                     : null,
//                 'requested_by_details' => $createdByUser ? [
//                     'id' => $createdByUser->id,
//                     'name' => trim(($createdByUser->first_name ?? '') . ' ' . ($createdByUser->last_name ?? '')),
//                     'roles' => $createdByUser->getRoleNames()->values()->all(),
//                     'profile_image' => $createdByUser->avatar_url ?? null,
//                 ] : null,
//                 'remarks' => null,
//                 'approval_log' => null,
//             ];

//             $applyFirstApproval($jobData, (int) $job->id);

//             $jobData['audit_log'] = null;

//             if (
//                 $request->user()->hasRole('super-admin')
//             ) {
//                 $jobData['audit_log'] =
//                     AuditLogService::getEntityLog(
//                         organizationId:
//                             $request->user()->organization_id
//                             ?? 1,

//                         module:
//                             'jobs',

//                         entityType:
//                             'job',

//                         entityId:
//                             $job->id
//                     );
//             }

//             /*
//             |--------------------------------------------------------------------------
//             | Company Module Preview
//             |--------------------------------------------------------------------------
//             */

//             $companyDetail = $job->companyDetail;

//             $jobData['company_module'] = $companyDetail
//                 ? [
//                     /*
//                     |--------------------------------------------------------------------------
//                     | Company
//                     |--------------------------------------------------------------------------
//                     */

//                     'company' => $companyDetail->company
//                         ? [
//                             'id' =>
//                                 $companyDetail->company->id,

//                             'company_code' =>
//                                 $companyDetail->company->company_code,

//                             'name' =>
//                                 $companyDetail->company->company_name,

//                             'legal_name' =>
//                                 $companyDetail->company->legal_name,

//                             'industry' =>
//                                 $companyDetail->company->industry,

//                             'status' =>
//                                 $companyDetail->company->status,
//                         ]
//                         : null,

//                     /*
//                     |--------------------------------------------------------------------------
//                     | Primary Recruiter / Primary HR
//                     |--------------------------------------------------------------------------
//                     */

//                     'primary_hr' => $companyDetail->primaryHr
//                         ? [
//                             'id' =>
//                                 $companyDetail->primaryHr->id,

//                             'name' =>
//                                 $companyDetail->primaryHr->full_name,

//                             'work_email' =>
//                                 $companyDetail->primaryHr->work_email,

//                             'designation' =>
//                                 $companyDetail->primaryHr->designation,

//                             'status' =>
//                                 $companyDetail->primaryHr->status,

//                             'is_primary' =>
//                                 (bool)
//                                 $companyDetail->primaryHr->is_primary,
//                         ]
//                         : null,

//                     /*
//                     |--------------------------------------------------------------------------
//                     | External Recruiter
//                     |--------------------------------------------------------------------------
//                     */

//                     'external_hr' => $companyDetail->externalHr
//                         ? [
//                             'id' =>
//                                 $companyDetail->externalHr->id,

//                             'name' =>
//                                 $companyDetail->externalHr->full_name,

//                             'work_email' =>
//                                 $companyDetail->externalHr->work_email,

//                             'designation' =>
//                                 $companyDetail->externalHr->designation,

//                             'status' =>
//                                 $companyDetail->externalHr->status,

//                             'is_primary' =>
//                                 (bool)
//                                 $companyDetail->externalHr->is_primary,
//                         ]
//                         : null,

//                     /*
//                     |--------------------------------------------------------------------------
//                     | Visibility
//                     |--------------------------------------------------------------------------
//                     */

//                     'visibility_type' =>
//                         $companyDetail->visibility_type,

//                     'visibility_user_ids' =>
//                         $companyDetail->visibility_type === 'selected'
//                             ? $job
//                                 ->visibilityUsers
//                                 ->pluck('id')
//                                 ->map(
//                                     fn ($userId) =>
//                                         (int) $userId
//                                 )
//                                 ->values()
//                             : collect([]),

//                     'visibility_users' =>
//                         $companyDetail->visibility_type === 'selected'
//                             ? $job
//                                 ->visibilityUsers
//                                 ->map(function ($visibilityUser) {
//                                     return [
//                                         'id' =>
//                                             $visibilityUser->id,

//                                         'name' =>
//                                             trim(
//                                                 ($visibilityUser->first_name ?? '') .
//                                                 ' ' .
//                                                 ($visibilityUser->last_name ?? '')
//                                             ),

//                                         'email' =>
//                                             $visibilityUser->email,

//                                         'mobile_number' =>
//                                             trim(
//                                                 ($visibilityUser->mobile_country_code ?? '') .
//                                                 ' ' .
//                                                 ($visibilityUser->mobile_number ?? '')
//                                             ),

//                                         'status' =>
//                                             $visibilityUser->status,
//                                     ];
//                                 })
//                                 ->values()
//                             : collect([]),

//                     /*
//                     |--------------------------------------------------------------------------
//                     | Internal Recruiter Responsibilities
//                     |--------------------------------------------------------------------------
//                     */

//                     'internal_recruiter_responsibilities' =>
//                         $job
//                             ->internalRecruiterResponsibilities
//                             ->map(function ($responsibility) {
//                                 return [
//                                     'id' =>
//                                         $responsibility->id,

//                                     'user_id' =>
//                                         $responsibility->user_id,

//                                     'user' =>
//                                         $responsibility->user
//                                             ? [
//                                                 'id' =>
//                                                     $responsibility->user->id,

//                                                 'name' =>
//                                                     trim(
//                                                         ($responsibility->user->first_name ?? '') .
//                                                         ' ' .
//                                                         ($responsibility->user->last_name ?? '')
//                                                     ),

//                                                 'email' =>
//                                                     $responsibility->user->email,

//                                                 'mobile_number' =>
//                                                     trim(
//                                                         ($responsibility->user->mobile_country_code ?? '') .
//                                                         ' ' .
//                                                         ($responsibility->user->mobile_number ?? '')
//                                                     ),

//                                                 'status' =>
//                                                     $responsibility->user->status,
//                                             ]
//                                             : null,

//                                     'job_approval' =>
//                                         (bool)
//                                         $responsibility->job_approval,

//                                     'sourcing' =>
//                                         (bool)
//                                         $responsibility->sourcing,

//                                     'cv_approval' =>
//                                         (bool)
//                                         $responsibility->cv_approval,
//                                 ];
//                             })
//                             ->values(),
//                 ]
//                 : null;

//             return response()->json(
//                 data_res(
//                     200,
//                     'Job preview fetched successfully.',
//                     $jobData
//                 ),
//                 200
//             );
//         }

//         /*
//         |--------------------------------------------------------------------------
//         | Workassist / ATS Posted Workassist Job
//         |--------------------------------------------------------------------------
//         */

//         $workassistJobId =
//             $mapping
//                 ? $mapping->external_job_id
//                 : $id;

//         $response = Http::withHeaders([
//             'authkey' =>
//                 env(
//                     'WORKASSIST_ATS_AUTH_KEY',
//                     'yPehu2u7yBe9eguuyAeAugeHaQynuRuyuvyp'
//                 ),

//             'Accept' =>
//                 'application/json',
//         ])->post(
//             rtrim(env('WORKASSIST_API_URL'), '/') . '/api/v1/ats/recruiter/job-preview',
//             [
//                 'job_id' =>
//                     $workassistJobId,

//                 'external_recruiter_ids' =>
//                     $externalRecruiterIds,

//                 'job_source' => $mapping ? 'ats_posted_workassist_job' : 'workassist_job',
//             ]
//         );

//         if (! $response->successful()) {
//             return response()->json(
//                 data_res(
//                     500,
//                     'Unable to fetch job preview from Workassist.',
//                     null
//                 ),
//                 500
//             );
//         }

//         $responseData =
//             $response->json();

//         $data =
//             $responseData['data']
//             ?? null;

//         if (
//             ($responseData['status'] ?? null) == 200
//             &&
//             ! empty($data)
//         ) {

//             /*
//             |--------------------------------------------------------------------------
//             | ATS Job Published To Workassist
//             |--------------------------------------------------------------------------
//             */

//             if ($mapping) {
//                 $createdByUser = User::select(
//                         'id',
//                         'first_name',
//                         'last_name',
//                         'email',
//                         'mobile_country_code',
//                         'mobile_number',
//                         'avatar'
//                     )
//                     ->where(
//                         'id',
//                         $mapping->published_by
//                     )
//                     ->first();

//                 /*
//                 |--------------------------------------------------------------------------
//                 | Existing Response
//                 |--------------------------------------------------------------------------
//                 */

//                 $responseData['data']['id'] =
//                     $mapping->ats_job_id;

//                 $responseData['data']['ats_job_id'] =
//                     $mapping->ats_job_id;

//                 $responseData['data']['workassist_job_id'] =
//                     $mapping->external_job_id;

//                 $responseData['data']['job_source'] =
//                     'ats_posted_workassist_job';

//                 /*
//                 |--------------------------------------------------------------------------
//                 | Pipeline ID From Job Pipeline Mapping
//                 |--------------------------------------------------------------------------
//                 */

//                 $responseData['data']['pipeline_id'] =
//                     JobPipelineMapping::query()
//                         ->where(
//                             'job_source',
//                             'ats_posted_workassist_job'
//                         )
//                         ->where(
//                             'job_id',
//                             $mapping->ats_job_id
//                         )
//                         ->value('pipeline_id');

//                 $responseData['data']['is_workassist_job'] =
//                     false;

//                 $responseData['data']['is_ats_posted_job'] =
//                     true;

//                 $responseData['data']['created_by_user'] =
//                     $this->formatAtsCreatedByUser(
//                         $createdByUser
//                     );

//                 $responseData['data']['workassist_mapping'] = [
//                     'ats_job_id' =>
//                         $mapping->ats_job_id,

//                     'external_job_id' =>
//                         $mapping->external_job_id,

//                     'external_platform' =>
//                         $mapping->external_platform,

//                     'published_by' =>
//                         $mapping->published_by,

//                     'external_recruiter_id' =>
//                         $mapping->external_recruiter_id,

//                     'sync_status' =>
//                         $mapping->sync_status,

//                     'sync_error' =>
//                         $mapping->sync_error,

//                     'published_at' =>
//                         $mapping->published_at,
//                 ];

//                 /*
//                 |--------------------------------------------------------------------------
//                 | Load Local ATS Company Module Data
//                 |--------------------------------------------------------------------------
//                 */

//                 $localAtsJob =
//                     JobBasicDetail::with([
//                         'companyDetail:id,job_basic_detail_id,company_id,primary_hr_contact_id,external_hr_contact_id,visibility_type',

//                         'companyDetail.company:id,company_code,company_name,legal_name,industry,status',

//                         'companyDetail.primaryHr:id,company_id,full_name,work_email,designation,status,is_primary',

//                         'companyDetail.externalHr:id,company_id,full_name,work_email,designation,status,is_primary',

//                         'visibilityUsers:id,first_name,last_name,email,mobile_country_code,mobile_number,status',

//                         'internalRecruiterResponsibilities:id,job_basic_detail_id,user_id,job_approval,sourcing,cv_approval',

//                         'internalRecruiterResponsibilities.user:id,first_name,last_name,email,mobile_country_code,mobile_number,status',
//                     ])
//                         ->where(
//                             'id',
//                             $mapping->ats_job_id
//                         )
//                         ->first();

//                 $companyDetail =
//                     $localAtsJob
//                         ? $localAtsJob->companyDetail
//                         : null;

//                 /*
//                 |--------------------------------------------------------------------------
//                 | Company Module Preview
//                 |--------------------------------------------------------------------------
//                 */

//                 $responseData['data']['company_module'] =
//                     $companyDetail
//                         ? [
//                             'company' =>
//                                 $companyDetail->company
//                                     ? [
//                                         'id' =>
//                                             $companyDetail->company->id,

//                                         'company_code' =>
//                                             $companyDetail->company->company_code,

//                                         'name' =>
//                                             $companyDetail->company->company_name,

//                                         'legal_name' =>
//                                             $companyDetail->company->legal_name,

//                                         'industry' =>
//                                             $companyDetail->company->industry,

//                                         'status' =>
//                                             $companyDetail->company->status,
//                                     ]
//                                     : null,

//                             'primary_hr' =>
//                                 $companyDetail->primaryHr
//                                     ? [
//                                         'id' =>
//                                             $companyDetail->primaryHr->id,

//                                         'name' =>
//                                             $companyDetail->primaryHr->full_name,

//                                         'work_email' =>
//                                             $companyDetail->primaryHr->work_email,

//                                         'designation' =>
//                                             $companyDetail->primaryHr->designation,

//                                         'status' =>
//                                             $companyDetail->primaryHr->status,

//                                         'is_primary' =>
//                                             (bool)
//                                             $companyDetail->primaryHr->is_primary,
//                                     ]
//                                     : null,

//                             'external_hr' =>
//                                 $companyDetail->externalHr
//                                     ? [
//                                         'id' =>
//                                             $companyDetail->externalHr->id,

//                                         'name' =>
//                                             $companyDetail->externalHr->full_name,

//                                         'work_email' =>
//                                             $companyDetail->externalHr->work_email,

//                                         'designation' =>
//                                             $companyDetail->externalHr->designation,

//                                         'status' =>
//                                             $companyDetail->externalHr->status,

//                                         'is_primary' =>
//                                             (bool)
//                                             $companyDetail->externalHr->is_primary,
//                                     ]
//                                     : null,

//                             /*
//                             |--------------------------------------------------------------------------
//                             | Visibility
//                             |--------------------------------------------------------------------------
//                             */

//                             'visibility_type' =>
//                                 $companyDetail->visibility_type,

//                             'visibility_user_ids' =>
//                                 $companyDetail->visibility_type === 'selected'
//                                     ? $localAtsJob
//                                         ->visibilityUsers
//                                         ->pluck('id')
//                                         ->map(
//                                             fn ($userId) =>
//                                                 (int) $userId
//                                         )
//                                         ->values()
//                                     : collect([]),

//                             'visibility_users' =>
//                                 $companyDetail->visibility_type === 'selected'
//                                     ? $localAtsJob
//                                         ->visibilityUsers
//                                         ->map(function ($visibilityUser) {
//                                             return [
//                                                 'id' =>
//                                                     $visibilityUser->id,

//                                                 'name' =>
//                                                     trim(
//                                                         ($visibilityUser->first_name ?? '') .
//                                                         ' ' .
//                                                         ($visibilityUser->last_name ?? '')
//                                                     ),

//                                                 'email' =>
//                                                     $visibilityUser->email,

//                                                 'mobile_number' =>
//                                                     trim(
//                                                         ($visibilityUser->mobile_country_code ?? '') .
//                                                         ' ' .
//                                                         ($visibilityUser->mobile_number ?? '')
//                                                     ),

//                                                 'status' =>
//                                                     $visibilityUser->status,
//                                             ];
//                                         })
//                                         ->values()
//                                     : collect([]),

//                             /*
//                             |--------------------------------------------------------------------------
//                             | Responsibilities
//                             |--------------------------------------------------------------------------
//                             */

//                             'internal_recruiter_responsibilities' =>
//                                 $localAtsJob
//                                     ->internalRecruiterResponsibilities
//                                     ->map(function ($responsibility) {
//                                         return [
//                                             'id' =>
//                                                 $responsibility->id,

//                                             'user_id' =>
//                                                 $responsibility->user_id,

//                                             'user' =>
//                                                 $responsibility->user
//                                                     ? [
//                                                         'id' =>
//                                                             $responsibility->user->id,

//                                                         'name' =>
//                                                             trim(
//                                                                 ($responsibility->user->first_name ?? '') .
//                                                                 ' ' .
//                                                                 ($responsibility->user->last_name ?? '')
//                                                             ),

//                                                         'email' =>
//                                                             $responsibility->user->email,

//                                                         'mobile_number' =>
//                                                             trim(
//                                                                 ($responsibility->user->mobile_country_code ?? '') .
//                                                                 ' ' .
//                                                                 ($responsibility->user->mobile_number ?? '')
//                                                             ),

//                                                         'status' =>
//                                                             $responsibility->user->status,
//                                                     ]
//                                                     : null,

//                                             'job_approval' =>
//                                                 (bool)
//                                                 $responsibility->job_approval,

//                                             'sourcing' =>
//                                                 (bool)
//                                                 $responsibility->sourcing,

//                                             'cv_approval' =>
//                                                 (bool)
//                                                 $responsibility->cv_approval,
//                                         ];
//                                     })
//                                     ->values(),
//                         ]
//                         : null;
//             } else {

//                 /*
//                 |--------------------------------------------------------------------------
//                 | Pure Workassist Job
//                 |--------------------------------------------------------------------------
//                 */

//                 $externalRecruiterId =
//                     data_get(
//                         $responseData,
//                         'data.recruiter.id'
//                     )
//                     ??
//                     data_get(
//                         $responseData,
//                         'data.recruiter_id'
//                     );

//                 $workassistUserMapping =
//                     $externalRecruiterId
//                         ? AtsUserRecruiterMapping::with(
//                             'atsUser:id,first_name,last_name,email,mobile_country_code,mobile_number,avatar'
//                         )
//                             ->whereIn(
//                                 'ats_user_id',
//                                 $visibleUserIds
//                             )
//                             ->where(
//                                 'external_platform',
//                                 'workassist'
//                             )
//                             ->where(
//                                 'is_active',
//                                 true
//                             )
//                             ->where(
//                                 'external_recruiter_id',
//                                 $externalRecruiterId
//                             )
//                             ->first()
//                         : null;

//                 /*
//                 |--------------------------------------------------------------------------
//                 | Existing Response
//                 |--------------------------------------------------------------------------
//                 */

//                 $responseData['data']['id'] =
//                     $workassistJobId;

//                 $responseData['data']['ats_job_id'] =
//                     null;

//                 $responseData['data']['workassist_job_id'] =
//                     $workassistJobId;

//                 $responseData['data']['job_source'] =
//                     'workassist_job';

//                 /*
//                 |--------------------------------------------------------------------------
//                 | Pipeline ID From Job Pipeline Mapping
//                 |--------------------------------------------------------------------------
//                 */

//                 $responseData['data']['pipeline_id'] =
//                     JobPipelineMapping::query()
//                         ->where(
//                             'job_source',
//                             'workassist_job'
//                         )
//                         ->where(function ($query) use ($workassistJobId) {
//                             $query
//                                 ->where(
//                                     'job_id',
//                                     $workassistJobId
//                                 )
//                                 ->orWhere(
//                                     'external_job_id',
//                                     $workassistJobId
//                                 );
//                         })
//                         ->value('pipeline_id');

//                 $responseData['data']['is_workassist_job'] =
//                     true;

//                 $responseData['data']['is_ats_posted_job'] =
//                     false;

//                 $responseData['data']['created_by_user'] =
//                     $workassistUserMapping
//                         ? $this->formatAtsCreatedByUser(
//                             $workassistUserMapping->atsUser
//                         )
//                         : null;

//                 $responseData['data']['workassist_mapping'] =
//                     $workassistUserMapping
//                         ? [
//                             'ats_user_id' =>
//                                 $workassistUserMapping->ats_user_id,

//                             'external_recruiter_id' =>
//                                 $workassistUserMapping->external_recruiter_id,

//                             'external_platform' =>
//                                 $workassistUserMapping->external_platform,

//                             'external_email' =>
//                                 $workassistUserMapping->external_email,

//                             'external_mobile' =>
//                                 $workassistUserMapping->external_mobile,

//                             'is_active' =>
//                                 $workassistUserMapping->is_active,
//                         ]
//                         : null;

//                 /*
//                  * Pure Workassist job has no ATS company mapping.
//                  */
//                 $responseData['data']['company_module'] =
//                     null;
//             }
//         }

//         if (
//             isset($responseData['data'])
//             && is_array($responseData['data'])
//         ) {
//             $responseData['data']['audit_log'] = null;

//             if (
//                 $request->user()->hasRole('super-admin')
//                 && $mapping
//                 && ! empty($mapping->ats_job_id)
//             ) {
//                 $responseData['data']['audit_log'] =
//                     AuditLogService::getEntityLog(
//                         organizationId:
//                             $request->user()->organization_id
//                             ?? 1,

//                         module:
//                             'jobs',

//                         entityType:
//                             'job',

//                         entityId:
//                             (int) $mapping->ats_job_id
//                     );
//             }
//         }

//         // Resolve approval designation from ATS roles, not Workassist job role.
//         if (($responseData['status'] ?? null) == 200 && ! empty($responseData['data']['approval_details']['approved_by'])) {
//             $approvalPerson = $responseData['data']['approval_details']['approved_by'];
//             $workassistApprover = $responseData['data']['approved_by'] ?? [];
//             $approverEmail = data_get($workassistApprover, 'email');
//             $atsApprover = $approverEmail
//                 ? User::where('email', $approverEmail)->first()
//                 : null;

//             if (! $atsApprover && ! empty($approvalPerson['id'])) {
//                 $mappedAtsUserId = AtsUserRecruiterMapping::where('external_platform', 'workassist')
//                     ->where('external_recruiter_id', $approvalPerson['id'])
//                     ->value('ats_user_id');
//                 $atsApprover = $mappedAtsUserId ? User::find($mappedAtsUserId) : null;
//             }

//             $atsRoles = $atsApprover ? $atsApprover->getRoleNames()->values()->all() : [];
//             $responseData['data']['approval_details']['approved_by']['designation'] = $atsRoles;
//         }

//         if (($responseData['status'] ?? null) == 200 && $mapping && is_array($responseData['data'] ?? null)) {
//             $applyFirstApproval($responseData['data'], (int) $mapping->ats_job_id);
//         }

//         return response()->json(
//             $responseData,
//             $response->status()
//         );

//     } catch (Exception $e) {
//         Log::error(
//             'Job preview error: ' .
//             $e->getMessage()
//         );

//         return response()->json(
//             data_res(
//                 500,
//                 Config::get(
//                     'api_messages.went_wrong'
//                 ),
//                 null
//             ),
//             500
//         );
//     }
// }




public function job_preview(Request $request, $id)
{
    try {
        $user = $request->user();
        $isSuperAdmin = $user->hasRole('super-admin');
        $jobSource = $request->input('job_source');
        $visibleUserIds = $isSuperAdmin
            ? User::where('organization_id', $user->organization_id)->pluck('id')->all()
            : [(int) $user->id];

        $externalRecruiterIds = AtsUserRecruiterMapping::whereIn('ats_user_id', $visibleUserIds)
            ->where('organization_id', $user->organization_id)
            ->where('external_platform', 'workassist')
            ->where('is_active', true)
            ->pluck('external_recruiter_id')->filter()->unique()->values()->all();

        // Resolve the latest recorded decision matching the current status without changing current status.
        $applyLatestApproval = function (array &$data, int $atsJobId): void {
            $events = \App\Models\Audit\AtsAuditLog::query()
                ->where('module', 'job_approvals')
                ->where('entity_type', 'job_approval')
                ->where('entity_id', $atsJobId)
                ->get()->flatMap(fn ($log) => $log->activity_logs ?? []);

            $currentStatus = (int) ($data['status_id'] ?? 0);
            if (! in_array($currentStatus, [26, 28], true)) {
                return;
            }

            $latest = $events->reverse()->first(fn ($event) =>
                in_array(data_get($event, 'data.approval.action'), ['Active', 'Approved', 'Rejected'], true)
                && ! empty($event['ats_user_id']) && ! empty($event['datetime'])
            );
            $expectedActions = $currentStatus === 28 ? ['Rejected'] : ['Active', 'Approved'];
            if (! $latest || ! in_array(data_get($latest, 'data.approval.action'), $expectedActions, true)) {
                return;
            }

            if (! $latest || ! is_array($data['approval_details'] ?? null)) {
                return;
            }

            $reviewer = User::find($latest['ats_user_id']);
            $name = $latest['actor_name'] ?? null;
            $date = $data['approval_details']['decision_date']
                ?? ($currentStatus === 28 ? ($data['rejected_date'] ?? null) : ($data['approved_date'] ?? null))
                ?? Carbon::parse($latest['datetime'], config('app.timezone', 'UTC'))->setTimezone('Asia/Kolkata')->format('Y-m-d H:i:s');
            $person = [
                'id' => (int) $latest['ats_user_id'],
                'name' => $name,
                'designation' => $reviewer ? $reviewer->getRoleNames()->values()->all() : [],
                'profile_image' => $reviewer?->avatar_url,
                'initials' => collect(preg_split('/\s+/', trim((string) $name)))
                    ->filter()->take(2)->map(fn ($part) => mb_strtoupper(mb_substr($part, 0, 1)))->implode('') ?: null,
            ];
            $data['approval_details']['approved_by'] = array_replace($data['approval_details']['approved_by'] ?? [], $person);
            $data['approval_details']['decision_date'] = $date;
            $data['approval_details']['decision_date_display'] = Carbon::parse($date)->format('d M Y, h:i A');
            $data['approval_details']['status'] = $currentStatus === 28 ? 'Rejected' : 'Approved';
            $data['approval_details']['remarks'] = $currentStatus === 28
                ? data_get($latest, 'data.approval.remark') : null;
            $data['approved_by'] = array_replace(is_array($data['approved_by'] ?? null) ? $data['approved_by'] : [], $person, [
                'email' => $reviewer?->email,
                'mobile_number' => $reviewer?->mobile_number,
            ]);
        };

        $atsJob = null;
        $mapping = null;
        $deny = fn () => response()->json(data_res(404, 'Job not found', null), 404);
        $publishedMappings = fn () => $this->atsWorkassistJobMappingQuery()
            ->where('sync_status', 'published')->whereNotNull('external_job_id');

        // ATS list IDs are local IDs. Explicit Workassist source uses external IDs.
        if ($jobSource !== 'workassist_job') {
            $localJob = JobBasicDetail::where('id', $id)->first();
            if ($localJob) {
                $atsJob = JobBasicDetail::where('id', $localJob->id)
                    ->when(! $isSuperAdmin, function ($query) use ($user) {
                        $query->where(function ($scope) use ($user) {
                            $scope->where('recruiter_id', $user->id)
                                ->orWhere(function ($all) {
                                    $all->whereIn('recruiter_id', User::where('organization_id', 1)->select('id'))
                                        ->whereHas('companyDetail', fn ($company) => $company->where('visibility_type', 'all'));
                                })
                                ->orWhereHas('visibilityUsers', fn ($visibility) => $visibility->where('users.id', $user->id))
                                ->orWhereHas('internalRecruiterResponsibilities', function ($responsibility) use ($user) {
                                    $responsibility->where('user_id', $user->id)
                                        ->where(function ($permissions) {
                                            $permissions->where('job_approval', 1)
                                                ->orWhere('sourcing', 1)->orWhere('cv_approval', 1);
                                        });
                                });
                        });
                    })->first();
                if (! $atsJob) {
                    return $deny();
                }
                $mapping = $publishedMappings()->where('ats_job_id', $atsJob->id)->first();
                if (($jobSource === 'ats_jobs_only' && $mapping)
                    || ($jobSource === 'ats_posted_workassist_job' && ! $mapping)) {
                    return $deny();
                }
            } elseif (in_array($jobSource, ['ats_jobs_only', 'ats_posted_workassist_job'], true)) {
                return $deny();
            }
        }

        if ($mapping) {
            // Only an already-authorized ATS job can grant its mapped recruiter scope.
            $externalRecruiterIds = $mapping->external_recruiter_id
                ? [(int) $mapping->external_recruiter_id]
                : AtsUserRecruiterMapping::where('ats_user_id', $atsJob->recruiter_id)
                    ->where('external_platform', 'workassist')->where('is_active', true)
                    ->pluck('external_recruiter_id')->filter()->unique()->values()->all();
        } elseif (! $atsJob && $publishedMappings()->where('external_job_id', $id)->exists()) {
            // Never treat a mapped ATS job as a pure Workassist job.
            return $deny();
        }

        // Workassist treats an empty recruiter scope as unrestricted.
        $externalRecruiterIds = $externalRecruiterIds ?: [-1];

        /*
        |--------------------------------------------------------------------------
        | ATS Job Only
        |--------------------------------------------------------------------------
        */

        if ($atsJob) {
            $job = JobBasicDetail::with([
                'jobLocation:id,country_id,state_id,city_name',
                'jobLocation.state:id,state_name',
                'preferredSkill:id,type,name,short_code',

                'workLevel:id,work_level_competency_id,job_basic_detail_id',
                'workLevel.workLevelCompetency:id,name',

                'coreCompetency:id,name,slug',
                'leadershipCompetency:id,name,slug',
                'roleSpecific:id,role_specific,job_basic_detail_id',

                'primaryResponsibilityDetail:id,job_basic_detail_id,does_reveal_company_name,display_company_name,primary_responsibilty,job_description,internship_type,internship_duration',

                'primaryResponsibilityDetail.preferredShift:id,type,name,short_code',
                'primaryResponsibilityDetail.jobType:id,type,name,short_code',
                'primaryResponsibilityDetail.WorkPlaceType:id,type,name,short_code',
                'primaryResponsibilityDetail.preferredGender:id,type,name,short_code',

                'primaryResponsibilityDetail.screeningQuestions:id,primary_responsibility_detail_id,master_question_id,question,is_mandate,type',
                'primaryResponsibilityDetail.screeningQuestions.options:id,job_screening_question_id,option',

                'status:id,name',
                'industry:id,name',
                'functionalArea:id,name',
                'specialization:id,name',

                /*
                |--------------------------------------------------------------------------
                | Company Module
                |--------------------------------------------------------------------------
                */

                'companyDetail:id,job_basic_detail_id,company_id,primary_hr_contact_id,external_hr_contact_id,visibility_type',

                'companyDetail.company:id,company_code,company_name,legal_name,industry,status',

                'companyDetail.primaryHr:id,company_id,full_name,work_email,designation,status,is_primary',

                'companyDetail.externalHr:id,company_id,full_name,work_email,designation,status,is_primary',

                'visibilityUsers:id,first_name,last_name,email,mobile_country_code,mobile_number,status',

                'internalRecruiterResponsibilities:id,job_basic_detail_id,user_id,job_approval,sourcing,cv_approval',

                'internalRecruiterResponsibilities.user:id,first_name,last_name,email,mobile_country_code,mobile_number,status',
            ])
                ->where('id', $atsJob->id)
                ->first();

            if (! $job) {
                return response()->json(
                    data_res(
                        404,
                        'Job not found',
                        null
                    ),
                    404
                );
            }

        // Format only existing city_name values; preserve the jobLocation response structure.
        $job->jobLocation->each(function ($location) {
            $stateName = $location->state?->state_name;
            if ($stateName) {
                $location->city_name = $location->city_name . '-' . $stateName;
            }
            $location->unsetRelation('state');
        });

            $createdByUser = User::select(
                    'id',
                    'first_name',
                    'last_name',
                    'email',
                    'mobile_country_code',
                    'mobile_number',
                    'avatar'
                )
                ->where(
                    'id',
                    $job->recruiter_id
                )
                ->first();

            $approvedBy = null;

            if (! empty($job->status_changed_by_id)) {
                $approvedByUser = User::select(
                        'id',
                        'first_name',
                        'last_name',
                        'email',
                        'mobile_number'
                    )
                    ->where(
                        'id',
                        $job->status_changed_by_id
                    )
                    ->first();

                $approvedBy = $approvedByUser
                    ? [
                        'id' => $approvedByUser->id,
                        'name' => trim(
                            ($approvedByUser->first_name ?? '') . ' ' .
                            ($approvedByUser->last_name ?? '')
                        ),
                        'email' => $approvedByUser->email ?? null,
                        'mobile_number' => $approvedByUser->mobile_number ?? null,
                    ]
                    : null;
            }

            $jobData = $job->toArray();
            // ATS-only preview: resolve names from local ATS data without changing other job sources.
            $jobData['industry_name'] = $job->industry?->name ?? null;
            $jobData['functional_area_name'] = $job->functionalArea?->name ?? null;

            $jobData['specialization_id'] = $job->specialization_id ?? null;
            $jobData['specialization_name'] = method_exists($job, 'specialization') ? $job->specialization?->name : null;

            /*
            |--------------------------------------------------------------------------
            | ATS-only: Workassist-compatible preview fields (local ATS data only)
            | Existing ATS keys/relations and Workassist preview flow remain unchanged.
            |--------------------------------------------------------------------------
            */
            $primary = $job->primaryResponsibilityDetail;
            $jobData['functional_area'] = $job->functionalArea?->name ?? null;
            $jobData['display_company_name'] = $primary?->display_company_name;
            $jobData['does_reveal_company_name'] = $primary?->does_reveal_company_name;
            $jobData['company_name'] = $job->companyDetail?->company?->company_name
                ?? $primary?->display_company_name;
            $jobData['company_logo'] = '';
            $jobData['website_url'] = '';
            $jobData['job_description'] = $primary?->job_description;
            $jobData['primary_responsibilty'] = $primary?->primary_responsibilty;
            $jobData['job_location'] = $job->jobLocation->pluck('city_name')->values()->all();
            $jobData['preferred_skills'] = $job->preferredSkill->pluck('name')->values()->all();
            $jobData['job_type'] = $primary?->jobType?->pluck('name')->implode(', ') ?: null;
            $jobData['preferred_shift'] = $primary?->preferredShift?->pluck('name')->values()->all() ?? [];
            $jobData['work_place'] = $primary?->WorkPlaceType?->pluck('name')->values()->all() ?? [];
            $jobData['preferred_gender'] = $primary?->preferredGender?->pluck('name')->values()->all() ?? [];
            $jobData['internship_type'] = $primary?->internship_type;
            $jobData['internship_duration'] = $primary?->internship_duration;
            $jobData['work_level_competency_name'] = $job->workLevel?->workLevelCompetency?->name;
            $jobData['core_competencies'] = $job->coreCompetency->map(fn ($item) => [
                'id' => $item->pivot?->id,
                'job_basic_detail_id' => $job->id,
                'core_competency_id' => $item->id,
                'core_competency' => ['id' => $item->id, 'name' => $item->name],
            ])->values()->all();
            $jobData['job_leadership'] = $job->leadershipCompetency->map(fn ($item) => [
                'id' => $item->pivot?->id,
                'job_basic_detail_id' => $job->id,
                'leadership_competency_id' => $item->id,
                'leadership' => ['id' => $item->id, 'name' => $item->name],
            ])->values()->all();
            $jobData['job_role_specific'] = $job->roleSpecific->toArray();
            $jobData['educational_qualification'] = DB::table('ats_master_entities')
                ->where('id', $job->educational_qualification_id)
                ->value('name');
            $jobData['ctc_type_name'] = (int) $job->ctc_type === 1 ? 'Fixed'
                : ((int) $job->ctc_type === 2 ? 'Range' : null);
            $jobData['ctc_text'] = (int) $job->ctc_type === 1
                ? ($job->fixed_ctc !== null ? 'INR ' . number_format((float) $job->fixed_ctc) : null)
                : (($job->min_ctc !== null && $job->max_ctc !== null)
                    ? 'INR ' . number_format((float) $job->min_ctc) . ' - INR ' . number_format((float) $job->max_ctc)
                    : null);
            // ATS-only experience: resolve range master IDs to display values.
            $experienceMasters = DB::table('ats_master_range_entities')
                ->whereIn('id', array_values(array_filter([
                    $job->min_experience_id,
                    $job->max_experience_id,
                ])))
                ->get()
                ->keyBy('id');

            // ATS range master stores experience boundaries in min and max.
            $minMaster = $experienceMasters->get($job->min_experience_id);
            $maxMaster = $experienceMasters->get($job->max_experience_id);
            $minExperience = $minMaster !== null ? $minMaster->min : null;
            $maxExperience = $maxMaster !== null ? $maxMaster->max : null;
            $jobData['min_experience'] = $minExperience !== null ? (int) $minExperience : null;
            $jobData['max_experience'] = $maxExperience !== null ? (int) $maxExperience : null;
            $jobData['experience'] = $minExperience !== null && $maxExperience !== null
                ? $jobData['min_experience'] . ' - ' . $jobData['max_experience'] . ' Years'
                : null;
            $jobData['status_name'] = $job->status?->name;
            // ATS-only hiring manager uses the local ATS recruiter record.
            $recruiterName = $createdByUser
                ? trim(($createdByUser->first_name ?? '') . ' ' . ($createdByUser->last_name ?? ''))
                : null;
            $jobData['recruiter_name'] = $recruiterName ?: null;
            $jobData['recruiter'] = $createdByUser ? [
                'id' => $createdByUser->id,
                'name' => $recruiterName,
                'first_name' => $createdByUser->first_name,
                'last_name' => $createdByUser->last_name,
                'profile_image' => $createdByUser->avatar_url ?? null,
            ] : null;
            $jobData['questions'] = $primary?->screeningQuestions?->toArray() ?? [];
            $jobData['quiz_job_tagged'] = [];
            if ($mapping) {
                $jobData['industry_other'] = '';
                $jobData['skills_other'] = [];
                $jobData['qualification_other'] = '';
                $jobData['first_name'] = $createdByUser?->first_name ?? '';
                $jobData['middle_name'] = '';
                $jobData['last_name'] = $createdByUser?->last_name ?? '';
                $jobData['recruiter_role'] = $createdByUser?->getRoleNames()->implode(', ') ?? '';
                $jobData['recruiter_company'] = '';
                $jobData['about_recruiter'] = '';
                $jobData['profile_image'] = $createdByUser?->avatar_url;
                $jobData['published_language_name'] = $jobData['published_language_name'] ?? '';
                $jobData['remark'] = null;
                if ($jobData['recruiter']) {
                    $jobData['recruiter'] += [
                        'middle_name' => '',
                        'role' => $jobData['recruiter_role'],
                        'company_name' => '',
                        'company_logo' => '',
                        'website_url' => '',
                        'about_recruiter' => '',
                    ];
                }
            }



            /*
            |--------------------------------------------------------------------------
            | Existing Response
            |--------------------------------------------------------------------------
            */

            $jobData['id'] = $job->id;
            $jobData['ats_job_id'] = $job->id;
            $jobData['workassist_job_id'] = $mapping?->external_job_id;
            $jobData['job_source'] = $mapping ? 'ats_posted_workassist_job' : 'ats_jobs_only';

            /*
            |--------------------------------------------------------------------------
            | Pipeline ID From Job Pipeline Mapping
            |--------------------------------------------------------------------------
            */

            $jobData['pipeline_id'] =
                JobPipelineMapping::query()
                    ->where(
                        'job_source',
                        $jobData['job_source']
                    )
                    ->where(
                        'job_id',
                        $job->id
                    )
                    ->value('pipeline_id');

            $jobData['is_workassist_job'] = false;
            $jobData['is_ats_posted_job'] = (bool) $mapping;
            $jobData['workassist_mapping'] = $mapping ? [
                'ats_job_id' => $mapping->ats_job_id,
                'external_job_id' => $mapping->external_job_id,
                'external_platform' => $mapping->external_platform,
                'published_by' => $mapping->published_by,
                'external_recruiter_id' => $mapping->external_recruiter_id,
                'sync_status' => $mapping->sync_status,
                'sync_error' => $mapping->sync_error,
                'published_at' => $mapping->published_at,
            ] : null;

            $jobData['created_by_user'] =
                $this->formatAtsCreatedByUser(
                    $mapping ? User::find($mapping->published_by) : $createdByUser
                );

            $jobData['approved_by'] =
                $approvedBy;

            // Additive approval details for the Job Preview card.
            $approvalName = data_get($approvedBy, 'name');
            $approvalInitials = collect(preg_split('/\s+/', trim((string) $approvalName)))
                ->filter()->take(2)->map(fn ($part) => mb_strtoupper(mb_substr($part, 0, 1)))->implode('');
            $approvalDecisionDate = (int) $job->status_id === 26
                ? ($job->approved_date ?? null)
                : ((int) $job->status_id === 28 ? ($job->rejected_date ?? null) : null);
            $approvalStatus = (int) $job->status_id === 26 ? 'Approved'
                : ((int) $job->status_id === 28 ? 'Rejected' : 'Pending');
            $approvalReviewer = ! empty($approvedBy)
                ? User::find(data_get($approvedBy, 'id')) : null;
            $jobData['approval_details'] = [
                'status' => $approvalStatus,
                'approved_by' => [
                    'id' => data_get($approvedBy, 'id'),
                    'name' => $approvalName,
                    'designation' => $approvalReviewer ? $approvalReviewer->getRoleNames()->values()->all() : [],
                    'profile_image' => $approvalReviewer?->avatar_url ?? null,
                    'initials' => $approvalInitials ?: null,
                ],
                'decision_date' => $approvalDecisionDate,
                'decision_date_display' => $approvalDecisionDate
                    ? \Carbon\Carbon::parse($approvalDecisionDate)->format('d M Y, h:i A') : null,
                'requested_by' => $createdByUser
                    ? trim(($createdByUser->first_name ?? '') . ' ' . ($createdByUser->last_name ?? ''))
                    : null,
                'requested_by_details' => $createdByUser ? [
                    'id' => $createdByUser->id,
                    'name' => trim(($createdByUser->first_name ?? '') . ' ' . ($createdByUser->last_name ?? '')),
                    'roles' => $createdByUser->getRoleNames()->values()->all(),
                    'profile_image' => $createdByUser->avatar_url ?? null,
                ] : null,
                'remarks' => null,
                'approval_log' => null,
            ];

            $applyLatestApproval($jobData, (int) $job->id);

            $jobData['audit_log'] = null;

            if (
                $request->user()->hasRole('super-admin')
            ) {
                $jobData['audit_log'] =
                    AuditLogService::getEntityLog(
                        organizationId:
                            $request->user()->organization_id
                            ?? 1,

                        module:
                            'jobs',

                        entityType:
                            'job',

                        entityId:
                            $job->id
                    );
            }

            /*
            |--------------------------------------------------------------------------
            | Company Module Preview
            |--------------------------------------------------------------------------
            */

            $companyDetail = $job->companyDetail;

            $jobData['company_module'] = $companyDetail
                ? [
                    /*
                    |--------------------------------------------------------------------------
                    | Company
                    |--------------------------------------------------------------------------
                    */

                    'company' => $companyDetail->company
                        ? [
                            'id' =>
                                $companyDetail->company->id,

                            'company_code' =>
                                $companyDetail->company->company_code,

                            'name' =>
                                $companyDetail->company->company_name,

                            'legal_name' =>
                                $companyDetail->company->legal_name,

                            'industry' =>
                                $companyDetail->company->industry,

                            'status' =>
                                $companyDetail->company->status,
                        ]
                        : null,

                    /*
                    |--------------------------------------------------------------------------
                    | Primary Recruiter / Primary HR
                    |--------------------------------------------------------------------------
                    */

                    'primary_hr' => $companyDetail->primaryHr
                        ? [
                            'id' =>
                                $companyDetail->primaryHr->id,

                            'name' =>
                                $companyDetail->primaryHr->full_name,

                            'work_email' =>
                                $companyDetail->primaryHr->work_email,

                            'designation' =>
                                $companyDetail->primaryHr->designation,

                            'status' =>
                                $companyDetail->primaryHr->status,

                            'is_primary' =>
                                (bool)
                                $companyDetail->primaryHr->is_primary,
                        ]
                        : null,

                    /*
                    |--------------------------------------------------------------------------
                    | External Recruiter
                    |--------------------------------------------------------------------------
                    */

                    'external_hr' => $companyDetail->externalHr
                        ? [
                            'id' =>
                                $companyDetail->externalHr->id,

                            'name' =>
                                $companyDetail->externalHr->full_name,

                            'work_email' =>
                                $companyDetail->externalHr->work_email,

                            'designation' =>
                                $companyDetail->externalHr->designation,

                            'status' =>
                                $companyDetail->externalHr->status,

                            'is_primary' =>
                                (bool)
                                $companyDetail->externalHr->is_primary,
                        ]
                        : null,

                    /*
                    |--------------------------------------------------------------------------
                    | Visibility
                    |--------------------------------------------------------------------------
                    */

                    'visibility_type' =>
                        $companyDetail->visibility_type,

                    'visibility_user_ids' =>
                        $companyDetail->visibility_type === 'selected'
                            ? $job
                                ->visibilityUsers
                                ->pluck('id')
                                ->map(
                                    fn ($userId) =>
                                        (int) $userId
                                )
                                ->values()
                            : collect([]),

                    'visibility_users' =>
                        $companyDetail->visibility_type === 'selected'
                            ? $job
                                ->visibilityUsers
                                ->map(function ($visibilityUser) {
                                    return [
                                        'id' =>
                                            $visibilityUser->id,

                                        'name' =>
                                            trim(
                                                ($visibilityUser->first_name ?? '') .
                                                ' ' .
                                                ($visibilityUser->last_name ?? '')
                                            ),

                                        'email' =>
                                            $visibilityUser->email,

                                        'mobile_number' =>
                                            trim(
                                                ($visibilityUser->mobile_country_code ?? '') .
                                                ' ' .
                                                ($visibilityUser->mobile_number ?? '')
                                            ),

                                        'status' =>
                                            $visibilityUser->status,
                                    ];
                                })
                                ->values()
                            : collect([]),

                    /*
                    |--------------------------------------------------------------------------
                    | Internal Recruiter Responsibilities
                    |--------------------------------------------------------------------------
                    */

                    'internal_recruiter_responsibilities' =>
                        $job
                            ->internalRecruiterResponsibilities
                            ->map(function ($responsibility) {
                                return [
                                    'id' =>
                                        $responsibility->id,

                                    'user_id' =>
                                        $responsibility->user_id,

                                    'user' =>
                                        $responsibility->user
                                            ? [
                                                'id' =>
                                                    $responsibility->user->id,

                                                'name' =>
                                                    trim(
                                                        ($responsibility->user->first_name ?? '') .
                                                        ' ' .
                                                        ($responsibility->user->last_name ?? '')
                                                    ),

                                                'email' =>
                                                    $responsibility->user->email,

                                                'mobile_number' =>
                                                    trim(
                                                        ($responsibility->user->mobile_country_code ?? '') .
                                                        ' ' .
                                                        ($responsibility->user->mobile_number ?? '')
                                                    ),

                                                'status' =>
                                                    $responsibility->user->status,
                                            ]
                                            : null,

                                    'job_approval' =>
                                        (bool)
                                        $responsibility->job_approval,

                                    'sourcing' =>
                                        (bool)
                                        $responsibility->sourcing,

                                    'cv_approval' =>
                                        (bool)
                                        $responsibility->cv_approval,
                                ];
                            })
                            ->values(),
                ]
                : null;
                // START: APPROVAL QUERY SECTION

$jobData['query'] = app(
    \App\Services\Approvals\ApprovalQueryService::class
)->singleQueryFlags(
    $request->user(),
    'job',
    (int) $job->id
);

$jobData['can_raise_new_query'] = app(
    \App\Services\Approvals\ApprovalQueryService::class
)->canRaiseNewQuery(
    $request->user(),
    'job',
    (int) $job->id
);

// END: APPROVAL QUERY SECTION

            return response()->json(
                data_res(
                    200,
                    'Job preview fetched successfully.',
                    $jobData
                ),
                200
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Workassist / ATS Posted Workassist Job
        |--------------------------------------------------------------------------
        */

        $workassistJobId =
            $mapping
                ? $mapping->external_job_id
                : $id;

        $response = Http::withHeaders([
            'authkey' =>
                env(
                    'WORKASSIST_ATS_AUTH_KEY',
                    'yPehu2u7yBe9eguuyAeAugeHaQynuRuyuvyp'
                ),

            'Accept' =>
                'application/json',
        ])->post(
            rtrim(env('WORKASSIST_API_URL'), '/') . '/api/v1/ats/recruiter/job-preview',
            [
                'job_id' =>
                    $workassistJobId,

                'external_recruiter_ids' =>
                    $externalRecruiterIds,

                'job_source' => $mapping ? 'ats_posted_workassist_job' : 'workassist_job',
            ]
        );

        if (! $response->successful()) {
            return response()->json(
                data_res(
                    500,
                    'Unable to fetch job preview from Workassist.',
                    null
                ),
                500
            );
        }

        $responseData =
            $response->json();

        $data =
            $responseData['data']
            ?? null;

        if (
            ($responseData['status'] ?? null) == 200
            &&
            ! empty($data)
        ) {

            /*
            |--------------------------------------------------------------------------
            | ATS Job Published To Workassist
            |--------------------------------------------------------------------------
            */

            if ($mapping) {
                $createdByUser = User::select(
                        'id',
                        'first_name',
                        'last_name',
                        'email',
                        'mobile_country_code',
                        'mobile_number',
                        'avatar'
                    )
                    ->where(
                        'id',
                        $mapping->published_by
                    )
                    ->first();

                /*
                |--------------------------------------------------------------------------
                | Existing Response
                |--------------------------------------------------------------------------
                */

                $responseData['data']['id'] =
                    $mapping->ats_job_id;

                $responseData['data']['ats_job_id'] =
                    $mapping->ats_job_id;

                $responseData['data']['workassist_job_id'] =
                    $mapping->external_job_id;

                $responseData['data']['job_source'] =
                    'ats_posted_workassist_job';

                /*
                |--------------------------------------------------------------------------
                | Pipeline ID From Job Pipeline Mapping
                |--------------------------------------------------------------------------
                */

                $responseData['data']['pipeline_id'] =
                    JobPipelineMapping::query()
                        ->where(
                            'job_source',
                            'ats_posted_workassist_job'
                        )
                        ->where(
                            'job_id',
                            $mapping->ats_job_id
                        )
                        ->value('pipeline_id');

                $responseData['data']['is_workassist_job'] =
                    false;

                $responseData['data']['is_ats_posted_job'] =
                    true;

                $responseData['data']['created_by_user'] =
                    $this->formatAtsCreatedByUser(
                        $createdByUser
                    );

                $responseData['data']['workassist_mapping'] = [
                    'ats_job_id' =>
                        $mapping->ats_job_id,

                    'external_job_id' =>
                        $mapping->external_job_id,

                    'external_platform' =>
                        $mapping->external_platform,

                    'published_by' =>
                        $mapping->published_by,

                    'external_recruiter_id' =>
                        $mapping->external_recruiter_id,

                    'sync_status' =>
                        $mapping->sync_status,

                    'sync_error' =>
                        $mapping->sync_error,

                    'published_at' =>
                        $mapping->published_at,
                ];

                /*
                |--------------------------------------------------------------------------
                | Load Local ATS Company Module Data
                |--------------------------------------------------------------------------
                */

                $localAtsJob =
                    JobBasicDetail::with([
                        'companyDetail:id,job_basic_detail_id,company_id,primary_hr_contact_id,external_hr_contact_id,visibility_type',

                        'companyDetail.company:id,company_code,company_name,legal_name,industry,status',

                        'companyDetail.primaryHr:id,company_id,full_name,work_email,designation,status,is_primary',

                        'companyDetail.externalHr:id,company_id,full_name,work_email,designation,status,is_primary',

                        'visibilityUsers:id,first_name,last_name,email,mobile_country_code,mobile_number,status',

                        'internalRecruiterResponsibilities:id,job_basic_detail_id,user_id,job_approval,sourcing,cv_approval',

                        'internalRecruiterResponsibilities.user:id,first_name,last_name,email,mobile_country_code,mobile_number,status',
                    ])
                        ->where(
                            'id',
                            $mapping->ats_job_id
                        )
                        ->first();

                $companyDetail =
                    $localAtsJob
                        ? $localAtsJob->companyDetail
                        : null;

                /*
                |--------------------------------------------------------------------------
                | Company Module Preview
                |--------------------------------------------------------------------------
                */

                $responseData['data']['company_module'] =
                    $companyDetail
                        ? [
                            'company' =>
                                $companyDetail->company
                                    ? [
                                        'id' =>
                                            $companyDetail->company->id,

                                        'company_code' =>
                                            $companyDetail->company->company_code,

                                        'name' =>
                                            $companyDetail->company->company_name,

                                        'legal_name' =>
                                            $companyDetail->company->legal_name,

                                        'industry' =>
                                            $companyDetail->company->industry,

                                        'status' =>
                                            $companyDetail->company->status,
                                    ]
                                    : null,

                            'primary_hr' =>
                                $companyDetail->primaryHr
                                    ? [
                                        'id' =>
                                            $companyDetail->primaryHr->id,

                                        'name' =>
                                            $companyDetail->primaryHr->full_name,

                                        'work_email' =>
                                            $companyDetail->primaryHr->work_email,

                                        'designation' =>
                                            $companyDetail->primaryHr->designation,

                                        'status' =>
                                            $companyDetail->primaryHr->status,

                                        'is_primary' =>
                                            (bool)
                                            $companyDetail->primaryHr->is_primary,
                                    ]
                                    : null,

                            'external_hr' =>
                                $companyDetail->externalHr
                                    ? [
                                        'id' =>
                                            $companyDetail->externalHr->id,

                                        'name' =>
                                            $companyDetail->externalHr->full_name,

                                        'work_email' =>
                                            $companyDetail->externalHr->work_email,

                                        'designation' =>
                                            $companyDetail->externalHr->designation,

                                        'status' =>
                                            $companyDetail->externalHr->status,

                                        'is_primary' =>
                                            (bool)
                                            $companyDetail->externalHr->is_primary,
                                    ]
                                    : null,

                            /*
                            |--------------------------------------------------------------------------
                            | Visibility
                            |--------------------------------------------------------------------------
                            */

                            'visibility_type' =>
                                $companyDetail->visibility_type,

                            'visibility_user_ids' =>
                                $companyDetail->visibility_type === 'selected'
                                    ? $localAtsJob
                                        ->visibilityUsers
                                        ->pluck('id')
                                        ->map(
                                            fn ($userId) =>
                                                (int) $userId
                                        )
                                        ->values()
                                    : collect([]),

                            'visibility_users' =>
                                $companyDetail->visibility_type === 'selected'
                                    ? $localAtsJob
                                        ->visibilityUsers
                                        ->map(function ($visibilityUser) {
                                            return [
                                                'id' =>
                                                    $visibilityUser->id,

                                                'name' =>
                                                    trim(
                                                        ($visibilityUser->first_name ?? '') .
                                                        ' ' .
                                                        ($visibilityUser->last_name ?? '')
                                                    ),

                                                'email' =>
                                                    $visibilityUser->email,

                                                'mobile_number' =>
                                                    trim(
                                                        ($visibilityUser->mobile_country_code ?? '') .
                                                        ' ' .
                                                        ($visibilityUser->mobile_number ?? '')
                                                    ),

                                                'status' =>
                                                    $visibilityUser->status,
                                            ];
                                        })
                                        ->values()
                                    : collect([]),

                            /*
                            |--------------------------------------------------------------------------
                            | Responsibilities
                            |--------------------------------------------------------------------------
                            */

                            'internal_recruiter_responsibilities' =>
                                $localAtsJob
                                    ->internalRecruiterResponsibilities
                                    ->map(function ($responsibility) {
                                        return [
                                            'id' =>
                                                $responsibility->id,

                                            'user_id' =>
                                                $responsibility->user_id,

                                            'user' =>
                                                $responsibility->user
                                                    ? [
                                                        'id' =>
                                                            $responsibility->user->id,

                                                        'name' =>
                                                            trim(
                                                                ($responsibility->user->first_name ?? '') .
                                                                ' ' .
                                                                ($responsibility->user->last_name ?? '')
                                                            ),

                                                        'email' =>
                                                            $responsibility->user->email,

                                                        'mobile_number' =>
                                                            trim(
                                                                ($responsibility->user->mobile_country_code ?? '') .
                                                                ' ' .
                                                                ($responsibility->user->mobile_number ?? '')
                                                            ),

                                                        'status' =>
                                                            $responsibility->user->status,
                                                    ]
                                                    : null,

                                            'job_approval' =>
                                                (bool)
                                                $responsibility->job_approval,

                                            'sourcing' =>
                                                (bool)
                                                $responsibility->sourcing,

                                            'cv_approval' =>
                                                (bool)
                                                $responsibility->cv_approval,
                                        ];
                                    })
                                    ->values(),
                        ]
                        : null;
            } else {

                /*
                |--------------------------------------------------------------------------
                | Pure Workassist Job
                |--------------------------------------------------------------------------
                */

                $externalRecruiterId =
                    data_get(
                        $responseData,
                        'data.recruiter.id'
                    )
                    ??
                    data_get(
                        $responseData,
                        'data.recruiter_id'
                    );

                $workassistUserMapping =
                    $externalRecruiterId
                        ? AtsUserRecruiterMapping::with(
                            'atsUser:id,first_name,last_name,email,mobile_country_code,mobile_number,avatar'
                        )
                            ->whereIn(
                                'ats_user_id',
                                $visibleUserIds
                            )
                            ->where(
                                'external_platform',
                                'workassist'
                            )
                            ->where(
                                'is_active',
                                true
                            )
                            ->where(
                                'external_recruiter_id',
                                $externalRecruiterId
                            )
                            ->first()
                        : null;

                /*
                |--------------------------------------------------------------------------
                | Existing Response
                |--------------------------------------------------------------------------
                */

                $responseData['data']['id'] =
                    $workassistJobId;

                $responseData['data']['ats_job_id'] =
                    null;

                $responseData['data']['workassist_job_id'] =
                    $workassistJobId;

                $responseData['data']['job_source'] =
                    'workassist_job';

                /*
                |--------------------------------------------------------------------------
                | Pipeline ID From Job Pipeline Mapping
                |--------------------------------------------------------------------------
                */

                $responseData['data']['pipeline_id'] =
                    JobPipelineMapping::query()
                        ->where(
                            'job_source',
                            'workassist_job'
                        )
                        ->where(function ($query) use ($workassistJobId) {
                            $query
                                ->where(
                                    'job_id',
                                    $workassistJobId
                                )
                                ->orWhere(
                                    'external_job_id',
                                    $workassistJobId
                                );
                        })
                        ->value('pipeline_id');

                $responseData['data']['is_workassist_job'] =
                    true;

                $responseData['data']['is_ats_posted_job'] =
                    false;

                $responseData['data']['created_by_user'] =
                    $workassistUserMapping
                        ? $this->formatAtsCreatedByUser(
                            $workassistUserMapping->atsUser
                        )
                        : null;

                $responseData['data']['workassist_mapping'] =
                    $workassistUserMapping
                        ? [
                            'ats_user_id' =>
                                $workassistUserMapping->ats_user_id,

                            'external_recruiter_id' =>
                                $workassistUserMapping->external_recruiter_id,

                            'external_platform' =>
                                $workassistUserMapping->external_platform,

                            'external_email' =>
                                $workassistUserMapping->external_email,

                            'external_mobile' =>
                                $workassistUserMapping->external_mobile,

                            'is_active' =>
                                $workassistUserMapping->is_active,
                        ]
                        : null;

                /*
                 * Pure Workassist job has no ATS company mapping.
                 */
                $responseData['data']['company_module'] =
                    null;
            }
        }

        if (
            isset($responseData['data'])
            && is_array($responseData['data'])
        ) {
            $responseData['data']['audit_log'] = null;

            if (
                $request->user()->hasRole('super-admin')
                && $mapping
                && ! empty($mapping->ats_job_id)
            ) {
                $responseData['data']['audit_log'] =
                    AuditLogService::getEntityLog(
                        organizationId:
                            $request->user()->organization_id
                            ?? 1,

                        module:
                            'jobs',

                        entityType:
                            'job',

                        entityId:
                            (int) $mapping->ats_job_id
                    );
            }
        }

        // Resolve approval designation from ATS roles, not Workassist job role.
        if (($responseData['status'] ?? null) == 200 && ! empty($responseData['data']['approval_details']['approved_by'])) {
            $approvalPerson = $responseData['data']['approval_details']['approved_by'];
            $workassistApprover = $responseData['data']['approved_by'] ?? [];
            $approverEmail = data_get($workassistApprover, 'email');
            $atsApprover = $approverEmail
                ? User::where('email', $approverEmail)->first()
                : null;

            if (! $atsApprover && ! empty($approvalPerson['id'])) {
                $mappedAtsUserId = AtsUserRecruiterMapping::where('external_platform', 'workassist')
                    ->where('external_recruiter_id', $approvalPerson['id'])
                    ->value('ats_user_id');
                $atsApprover = $mappedAtsUserId ? User::find($mappedAtsUserId) : null;
            }

            $atsRoles = $atsApprover ? $atsApprover->getRoleNames()->values()->all() : [];
            $responseData['data']['approval_details']['approved_by']['designation'] = $atsRoles;
        }

        if (($responseData['status'] ?? null) == 200 && $mapping && is_array($responseData['data'] ?? null)) {
            $applyLatestApproval($responseData['data'], (int) $mapping->ats_job_id);
        }
        // START: APPROVAL QUERY SECTION

if (
    ($responseData['status'] ?? null) == 200
    && is_array($responseData['data'] ?? null)
) {
    $responseData['data']['query'] = $mapping
        ? app(
            \App\Services\Approvals\ApprovalQueryService::class
        )->singleQueryFlags(
            $request->user(),
            'job',
            (int) $mapping->ats_job_id
        )
        : null;

    $responseData['data']['can_raise_new_query'] = $mapping
        ? app(
            \App\Services\Approvals\ApprovalQueryService::class
        )->canRaiseNewQuery(
            $request->user(),
            'job',
            (int) $mapping->ats_job_id
        )
        : false;
}

// END: APPROVAL QUERY SECTION

        return response()->json(
            $responseData,
            $response->status()
        );

    } catch (Exception $e) {
        Log::error(
            'Job preview error: ' .
            $e->getMessage()
        );

        return response()->json(
            data_res(
                500,
                Config::get(
                    'api_messages.went_wrong'
                ),
                null
            ),
            500
        );
    }
}



private function formatAtsCreatedByUser($user): ?array
{
    if (! $user) {
        return null;
    }

    return [
        'id' => $user->id,
        'name' => trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? '')),
        'email' => $user->email,
        'country_code' => $user->mobile_country_code,
        'mobile_number' => $user->mobile_number,
        'avatar' => $user->avatar_url ?? null,
    ];
}



public function job_create(Request $request)
{
    if ($request->boolean('publish_to_workassist')) {
        $request->merge(['publish_to_workassist' => true, 'is_published_ats' => false]);
        $jobSource = 'ats_posted_workassist_job';
    } elseif ($request->boolean('is_published_ats')) {
        $request->merge(['publish_to_workassist' => false, 'is_published_ats' => true]);
        $jobSource = 'ats_jobs_only';
    } else {
        return response()->json(data_res(422, 'Job source is missing.', null), 422);
    }

    $duplicateJobLock = null;
    $duplicateJobCacheKey = null;
    $duplicateJobFingerprint = null;

    DB::beginTransaction();

    try {
        $validator = Validator::make($request->all(), [
            'job_title' => 'required|string|min:10|max:100',

            'industry_id' => 'required|exists:ats_master_entities,id',
            'specialization_id' => 'nullable|integer|exists:ats_master_entities,id',
            'industry_other' => $request->industry_id == '1989'
                ? 'required|string'
                : 'nullable|string',

            'functional_area_id' => 'required|exists:ats_master_functional_areas,id',
            'functional_area_other' => 'nullable|string',

            'min_experience_id' => 'required|exists:ats_master_range_entities,id',
            'max_experience_id' => 'required|exists:ats_master_range_entities,id',

            'ctc_type' => 'nullable|numeric|in:0,1,2,3',

            'fixed_ctc' => in_array($request->ctc_type, [1, 3])
                ? 'required|numeric|min:100000'
                : 'nullable|numeric',

            'min_ctc' => $request->ctc_type == 2
                ? 'required|numeric|min:100000'
                : 'nullable|numeric',

            'max_ctc' => $request->ctc_type == 2
                ? 'required|numeric|min:100000'
                : 'nullable|numeric',

            'educational_qualification_id' =>
                'required|exists:ats_master_entities,id',

            'qualification_other' =>
                $request->educational_qualification_id == '1991'
                    ? 'required|string'
                    : 'nullable|string',

            'num_open_position' => 'nullable|numeric',

            'job_location_id' => 'required|array',
            'job_location_id.*' => 'numeric',

            'preferred_skill_id' => 'required|array',
            'preferred_skill_id.*' => 'numeric',
            'skills_other' => 'nullable|string',

            'work_level_competency_id' =>
                'required|exists:ats_master_work_level_competency,id',

            'core_competency_id' => 'required|array',
            'core_competency_id.*' => 'numeric',

            'leadership_competency_id' => 'required|array',
            'leadership_competency_id.*' => 'numeric',

            'role_specific' => 'nullable|array',
            'role_specific.*' => 'string',

            'does_reveal_company_name' =>
                'required|numeric|in:1,2',

            'display_company_name' =>
                'required|string',

            'primary_responsibilty' =>
                'required|string|max:500',

            'job_description' =>
                'required|string|max:5000',

            'internship_type' =>
                'nullable|string',

            'internship_duration' =>
                'nullable|string',

            'preferred_shift_id' =>
                'nullable|array',

            'preferred_shift_id.*' =>
                'numeric',

            'job_type_id' =>
                'required|array',

            'job_type_id.*' =>
                'numeric',

            'work_place_id' =>
                'nullable|array',

            'work_place_id.*' =>
                'numeric',

            'preferred_gender_id' =>
                'nullable|array',

            'preferred_gender_id.*' =>
                'numeric',

            'questionnaire' =>
                'nullable|array',

            'questionnaire.*.master_question_id' =>
                'nullable',

            'questionnaire.*.question' =>
                'required|string',

            'questionnaire.*.is_mandate' =>
                'required|boolean',

            'questionnaire.*.type' =>
                'required|string',

            'questionnaire.*.options' =>
                'nullable|array',

            'publish_language' =>
                'required|string',

            'publish_to_workassist' =>
                'nullable|boolean',

            /*
            |--------------------------------------------------------------------------
            | Pipeline
            |--------------------------------------------------------------------------
            */

            'pipeline_id' =>
                'nullable|integer|exists:ats_pipelines,id',

            /*
            |--------------------------------------------------------------------------
            | Company Module
            |--------------------------------------------------------------------------
            */

            'company_id' =>
                'nullable|integer|exists:ats_companies,id',

            'primary_hr_contact_id' =>
                $request->filled('company_id')
                    ? 'required|integer|exists:ats_company_hr_contacts,id'
                    : 'nullable|integer|exists:ats_company_hr_contacts,id',

            'external_hr_contact_id' =>
                $request->filled('company_id')
                    ? 'required|integer|exists:ats_company_hr_contacts,id'
                    : 'nullable|integer|exists:ats_company_hr_contacts,id',

            /*
            |--------------------------------------------------------------------------
            | Visibility
            |--------------------------------------------------------------------------
            */

            'visibility_type' =>
                $request->filled('company_id')
                    ? 'required|in:all,selected'
                    : 'nullable|in:all,selected',

            'visibility_user_ids' =>
                $request->filled('company_id') &&
                $request->visibility_type === 'selected'
                    ? 'required|array|min:1'
                    : 'nullable|array',

            'visibility_user_ids.*' =>
                'integer|distinct|exists:users,id',

            /*
            |--------------------------------------------------------------------------
            | Internal Recruiter Responsibilities
            |--------------------------------------------------------------------------
            */

            'internal_recruiter_responsibilities' =>
                'nullable|array',

            'internal_recruiter_responsibilities.*.user_id' =>
                'required|integer|distinct|exists:users,id',

            'internal_recruiter_responsibilities.*.job_approval' =>
                'required|boolean',

            'internal_recruiter_responsibilities.*.sourcing' =>
                'required|boolean',

            'internal_recruiter_responsibilities.*.cv_approval' =>
                'required|boolean',
        ]);

        $validator->after(function ($validator) use ($request) {

            /*
            |--------------------------------------------------------------------------
            | Existing Validation
            |--------------------------------------------------------------------------
            */

            if (
                $request->ctc_type == 2
                &&
                $request->max_ctc < $request->min_ctc
            ) {
                $validator
                    ->errors()
                    ->add(
                        'max_ctc',
                        'Max CTC must be greater than or equal to Min CTC.'
                    );
            }

            if (
                in_array(
                    '1987',
                    $request->preferred_skill_id ?? []
                )
                &&
                empty($request->skills_other)
            ) {
                $validator
                    ->errors()
                    ->add(
                        'skills_other',
                        'Skills other is required.'
                    );
            }

            /*
            |--------------------------------------------------------------------------
            | Pipeline Must Be Active And Belong To Same Organization
            |--------------------------------------------------------------------------
            */

            if ($request->filled('pipeline_id') && $request->user()) {
                $pipelineExists =
                    Pipeline::query()
                        ->where(
                            'id',
                            $request->pipeline_id
                        )
                        ->where(
                            'organization_id',
                            $request->user()->organization_id
                        )
                        ->where(
                            'status',
                            'active'
                        )
                        ->exists();

                if (! $pipelineExists) {
                    $validator
                        ->errors()
                        ->add(
                            'pipeline_id',
                            'Selected pipeline is not active or does not belong to your organization.'
                        );
                }
            }

            /*
            |--------------------------------------------------------------------------
            | Company Must Be Active
            |--------------------------------------------------------------------------
            */

            if ($request->filled('company_id')) {
                $companyExists =
                    AtsCompany::query()
                        ->where(
                            'id',
                            $request->company_id
                        )
                        ->where(
                            'status',
                            'active'
                        )
                        ->exists();

                if (! $companyExists) {
                    $validator
                        ->errors()
                        ->add(
                            'company_id',
                            'Selected company is not active.'
                        );
                }
            }

            /*
            |--------------------------------------------------------------------------
            | Primary HR Must Belong To Company And Be Primary
            |--------------------------------------------------------------------------
            */

            if (
                $request->filled('company_id')
                &&
                $request->filled(
                    'primary_hr_contact_id'
                )
            ) {
                $primaryHrExists =
                    AtsCompanyHrContact::query()
                        ->where(
                            'id',
                            $request->primary_hr_contact_id
                        )
                        ->where(
                            'company_id',
                            $request->company_id
                        )
                        ->where(
                            'is_primary',
                            true
                        )
                        ->where(
                            'status',
                            'active'
                        )
                        ->exists();

                if (! $primaryHrExists) {
                    $validator
                        ->errors()
                        ->add(
                            'primary_hr_contact_id',
                            'Selected primary recruiter is not the active primary HR of the selected company.'
                        );
                }
            }

            /*
            |--------------------------------------------------------------------------
            | External Recruiter Must Belong To Selected Company
            |--------------------------------------------------------------------------
            */

            if (
                $request->filled('company_id')
                &&
                $request->filled(
                    'external_hr_contact_id'
                )
            ) {
                $externalHrExists =
                    AtsCompanyHrContact::query()
                        ->where(
                            'id',
                            $request->external_hr_contact_id
                        )
                        ->where(
                            'company_id',
                            $request->company_id
                        )
                        ->where(
                            'status',
                            'active'
                        )
                        ->exists();

                if (! $externalHrExists) {
                    $validator
                        ->errors()
                        ->add(
                            'external_hr_contact_id',
                            'Selected external recruiter does not belong to the selected company.'
                        );
                }
            }

            /*
            |--------------------------------------------------------------------------
            | Selected Visibility Users
            |--------------------------------------------------------------------------
            */

            if (
                $request->filled('company_id')
                &&
                $request->visibility_type === 'selected'
            ) {
                $requestedVisibilityIds =
                    collect(
                        $request->visibility_user_ids
                        ?? []
                    )
                        ->map(
                            fn ($id) =>
                                (int) $id
                        )
                        ->filter()
                        ->unique()
                        ->values();

                if (
                    $requestedVisibilityIds
                        ->isEmpty()
                ) {
                    $validator
                        ->errors()
                        ->add(
                            'visibility_user_ids',
                            'Please select at least one internal recruiter for selected visibility.'
                        );
                } elseif ($request->user()) {

                    $validVisibilityIds =
                        User::query()
                            ->where(
                                'organization_id',
                                $request
                                    ->user()
                                    ->organization_id
                            )
                            ->whereIn(
                                'id',
                                $requestedVisibilityIds
                                    ->all()
                            )
                            ->pluck('id')
                            ->map(
                                fn ($id) =>
                                    (int) $id
                            )
                            ->values();

                    $invalidVisibilityIds =
                        $requestedVisibilityIds
                            ->diff(
                                $validVisibilityIds
                            )
                            ->values();

                    if (
                        $invalidVisibilityIds
                            ->isNotEmpty()
                    ) {
                        $validator
                            ->errors()
                            ->add(
                                'visibility_user_ids',
                                'One or more selected visibility users are not valid ATS internal users.'
                            );
                    }
                }
            }

            /*
            |--------------------------------------------------------------------------
            | Internal Recruiter Responsibilities
            |--------------------------------------------------------------------------
            */

            if (
                $request->filled('company_id')
                &&
                is_array(
                    $request->internal_recruiter_responsibilities
                )
                &&
                $request->user()
            ) {
                $requestedInternalRecruiterIds =
                    collect(
                        $request
                            ->internal_recruiter_responsibilities
                    )
                        ->pluck('user_id')
                        ->filter()
                        ->map(
                            fn ($id) =>
                                (int) $id
                        )
                        ->unique()
                        ->values();

                $validInternalRecruiterIds =
                    User::query()
                        ->where(
                            'organization_id',
                            $request->user()->organization_id
                        )
                        ->whereIn(
                            'id',
                            $requestedInternalRecruiterIds->all()
                        )
                        ->pluck('id')
                        ->map(
                            fn ($id) =>
                                (int) $id
                        )
                        ->values();

                $invalidInternalRecruiterIds =
                    $requestedInternalRecruiterIds
                        ->diff(
                            $validInternalRecruiterIds
                        )
                        ->values();

                if (
                    $invalidInternalRecruiterIds
                        ->isNotEmpty()
                ) {
                    $validator
                        ->errors()
                        ->add(
                            'internal_recruiter_responsibilities',
                            'One or more internal recruiters are not valid ATS internal users of your organization.'
                        );
                }
            }
        });

        if ($validator->fails()) {
            return response()->json(
                data_res(
                    201,
                    Config::get(
                        'api_messages.invalid'
                    ),
                    $validator->errors()
                ),
                201
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Existing User / Workassist Mapping
        |--------------------------------------------------------------------------
        */

        $user = $request->user();

        if ($jobSource === 'ats_posted_workassist_job') {
        $recruiterMapping =
            $user
                ->workassistRecruiterMapping()
                ->first();

        if (
            ! $recruiterMapping
            ||
            ! $recruiterMapping
                ->external_recruiter_id
            ||
            ! $recruiterMapping
                ->external_auth_key
        ) {
            DB::rollBack();

            return response()->json(
                data_res(
                    403,
                    'Not allowed to post job. First register as recruiter in Workassist.',
                    null
                ),
                403
            );
        }

        if (! $recruiterMapping->is_active) {
            DB::rollBack();

            return response()->json(
                data_res(
                    403,
                    'Your Workassist account is not active. Contact admin to post job.',
                    null
                ),
                403
            );
        }

        }

        /*
        |--------------------------------------------------------------------------
        | Duplicate Job Create Protection
        |--------------------------------------------------------------------------
        | Prevents double-click / retry / parallel API hits from creating the same
        | job more than once. Existing job create logic remains unchanged.
        */

        $normalizeDuplicatePayload = function ($value) use (&$normalizeDuplicatePayload) {
            if (! is_array($value)) {
                return is_string($value)
                    ? trim($value)
                    : $value;
            }

            if (! array_is_list($value)) {
                ksort($value);
            }

            foreach ($value as $key => $item) {
                $value[$key] =
                    $normalizeDuplicatePayload($item);
            }

            return $value;
        };

        $duplicateJobPayload =
            $normalizeDuplicatePayload(
                $request->except([
                    '_token',
                ])
            );

        $duplicateJobFingerprint =
            hash(
                'sha256',
                json_encode([
                    'organization_id' =>
                        $user->organization_id
                        ?? 1,

                    'ats_user_id' =>
                        $user->id,

                    'payload' =>
                        $duplicateJobPayload,
                ])
            );

        $duplicateJobCacheKey =
            'ats:job-create:completed:' .
            $duplicateJobFingerprint;

        $duplicateJobLock =
            Cache::lock(
                'ats:job-create:lock:' .
                $duplicateJobFingerprint,
                300
            );

        if (! $duplicateJobLock->get()) {
            DB::rollBack();

            return response()->json(
                data_res(
                    409,
                    'Same job creation request is already being processed.',
                    null
                ),
                409
            );
        }

        if (Cache::has($duplicateJobCacheKey)) {
            $duplicateJobLock->release();

            DB::rollBack();

            return response()->json(
                data_res(
                    409,
                    'Same job has already been created. Please do not submit the job multiple times.',
                    null
                ),
                409
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Existing Job Basic Detail
        |--------------------------------------------------------------------------
        */

        $jobBasicDetail =
            new JobBasicDetail();

        $jobBasicDetail->recruiter_id =
            $user->id;

        $jobBasicDetail->job_title =
            $request->job_title;

        $jobBasicDetail->industry_id =
            $request->industry_id;

        $jobBasicDetail->specialization_id =
            $request->input('specialization_id');

        $jobBasicDetail->functional_area_id =
            $request->functional_area_id;

        $jobBasicDetail->min_experience_id =
            $request->min_experience_id;

        $jobBasicDetail->max_experience_id =
            $request->max_experience_id;

        $jobBasicDetail->ctc_type =
            $request->ctc_type;

        $jobBasicDetail->fixed_ctc =
            $request->fixed_ctc;

        $jobBasicDetail->min_ctc =
            $request->min_ctc;

        $jobBasicDetail->max_ctc =
            $request->max_ctc;

        $jobBasicDetail->educational_qualification_id =
            $request->educational_qualification_id;

        $jobBasicDetail->num_open_position =
            $request->num_open_position;

        $jobBasicDetail->industry_other =
            $request->industry_other;

        $jobBasicDetail->qualification_other =
            $request->qualification_other;

        $jobBasicDetail->functional_area_other =
            $request->functional_area_other;

        $jobBasicDetail->skills_other =
            $request->skills_other;

        $jobBasicDetail->job_post_stage =
            3;

        $jobBasicDetail->is_published = 2;
        $jobBasicDetail->status_id = $request->boolean('isDraft') ? 24 : 25;
        $jobBasicDetail->admin_status_id = $request->boolean('isDraft') ? 24 : 25;

        $jobBasicDetail->publish_language =
            $request->publish_language;

        /*
        |--------------------------------------------------------------------------
        | Job Create / Approval Request Time - Asia/Kolkata
        |--------------------------------------------------------------------------
        |
        | Same behavior as CV approval request.
        |
        | Example:
        | Job created at 11:52 AM
        | DB => 2026-08-29 11:52:xx
        |
        */

        $jobApprovalRequestedAt =
            Carbon::now(
                'Asia/Kolkata'
            )->format(
                'Y-m-d H:i:s'
            );

        $jobBasicDetail->job_post_date =
            $jobApprovalRequestedAt;

        /*
        |--------------------------------------------------------------------------
        | Keep Created Time Same As Approval Request Time
        |--------------------------------------------------------------------------
        */

        $jobBasicDetail->created_at =
            $jobApprovalRequestedAt;

        $jobBasicDetail->updated_at =
            $jobApprovalRequestedAt;

        $jobBasicDetail->slug =
            Str::slug(
                $request->job_title
            )
            . '-'
            . rand(
                1000,
                9999
            );

        $jobBasicDetail->save();

        /*
        |--------------------------------------------------------------------------
        | Company Module - Job Company Details
        |--------------------------------------------------------------------------
        */

        if ($request->filled('company_id')) {
            AtsJobCompanyDetail::create([
                'job_basic_detail_id' =>
                    $jobBasicDetail->id,

                'company_id' =>
                    $request->company_id,

                'primary_hr_contact_id' =>
                    $request->primary_hr_contact_id,

                'external_hr_contact_id' =>
                    $request->external_hr_contact_id,

                'visibility_type' =>
                    $request->visibility_type,
            ]);

            /*
            |--------------------------------------------------------------------------
            | Company Module - Visibility
            |--------------------------------------------------------------------------
            */

            if (
                $request->visibility_type ===
                'selected'
            ) {
                $visibilityUserIds =
                    collect(
                        $request->visibility_user_ids
                        ?? []
                    )
                        ->map(
                            fn ($id) =>
                                (int) $id
                        )
                        ->filter()
                        ->unique()
                        ->values()
                        ->all();

                $jobBasicDetail
                    ->visibilityUsers()
                    ->sync(
                        $visibilityUserIds
                    );
            } else {
                $jobBasicDetail
                    ->visibilityUsers()
                    ->sync([]);
            }

            /*
            |--------------------------------------------------------------------------
            | Company Module - Internal Recruiter Responsibilities
            |--------------------------------------------------------------------------
            */

            foreach (
                $request->input(
                    'internal_recruiter_responsibilities',
                    []
                )
                as $responsibility
            ) {
                AtsJobInternalRecruiterResponsibility::create([
                    'job_basic_detail_id' =>
                        $jobBasicDetail->id,

                    'user_id' =>
                        $responsibility[
                            'user_id'
                        ],

                    'job_approval' =>
                        $responsibility[
                            'job_approval'
                        ],

                    'sourcing' =>
                        $responsibility[
                            'sourcing'
                        ],

                    'cv_approval' =>
                        $responsibility[
                            'cv_approval'
                        ],
                ]);
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Existing Job Relations
        |--------------------------------------------------------------------------
        */

        $jobBasicDetail
            ->jobLocation()
            ->sync(
                $request->job_location_id
            );

        $jobBasicDetail
            ->preferredSkill()
            ->sync(
                $request->preferred_skill_id
            );

        JobWorkLevel::create([
            'job_basic_detail_id' =>
                $jobBasicDetail->id,

            'work_level_competency_id' =>
                $request
                    ->work_level_competency_id,
        ]);

        $jobBasicDetail
            ->coreCompetency()
            ->sync(
                $request
                    ->core_competency_id
            );

        $jobBasicDetail
            ->leadershipCompetency()
            ->sync(
                $request
                    ->leadership_competency_id
            );

        if ($request->role_specific) {
            foreach (
                $request->role_specific
                as $roleSpecific
            ) {
                JobRoleSpecific::create([
                    'job_basic_detail_id' =>
                        $jobBasicDetail->id,

                    'role_specific' =>
                        $roleSpecific,
                ]);
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Existing Primary Responsibility
        |--------------------------------------------------------------------------
        */

        $jobPrimaryResponsibilityDetail =
            new JobPrimaryResponsibilityDetail();

        $jobPrimaryResponsibilityDetail
            ->job_basic_detail_id =
            $jobBasicDetail->id;

        $jobPrimaryResponsibilityDetail
            ->does_reveal_company_name =
            $request
                ->does_reveal_company_name;

        $jobPrimaryResponsibilityDetail
            ->display_company_name =
            $request
                ->display_company_name;

        $jobPrimaryResponsibilityDetail
            ->primary_responsibilty =
            $request
                ->primary_responsibilty;

        $jobPrimaryResponsibilityDetail
            ->job_description =
            $request
                ->job_description;

        $jobPrimaryResponsibilityDetail
            ->internship_type =
            $request
                ->internship_type;

        $jobPrimaryResponsibilityDetail
            ->internship_duration =
            $request
                ->internship_duration;

        $jobPrimaryResponsibilityDetail
            ->save();

        $jobPrimaryResponsibilityDetail
            ->preferredShift()
            ->sync(
                $request
                    ->preferred_shift_id
            );

        $jobPrimaryResponsibilityDetail
            ->jobType()
            ->sync(
                $request
                    ->job_type_id
            );

        $jobPrimaryResponsibilityDetail
            ->WorkPlaceType()
            ->sync(
                $request
                    ->work_place_id
            );

        $jobPrimaryResponsibilityDetail
            ->preferredGender()
            ->sync(
                $request
                    ->preferred_gender_id
            );

        /*
        |--------------------------------------------------------------------------
        | Existing Questionnaire
        |--------------------------------------------------------------------------
        */

        if ($request->questionnaire) {
            foreach (
                $request->questionnaire
                as $questionData
            ) {
                $question =
                    new JobScreeningQuestion();

                $question
                    ->primary_responsibility_detail_id =
                    $jobPrimaryResponsibilityDetail
                        ->id;

                $question->question =
                    $questionData[
                        'question'
                    ];

                $question->is_mandate =
                    $questionData[
                        'is_mandate'
                    ];

                $question->type =
                    $questionData[
                        'type'
                    ];

                $question
                    ->master_question_id =
                    $questionData[
                        'master_question_id'
                    ]
                    ?? null;

                $question->save();

                if (
                    ! empty(
                        $questionData[
                            'options'
                        ]
                    )
                ) {
                    foreach (
                        $questionData[
                            'options'
                        ]
                        as $option
                    ) {
                        JobScreeningOption::create([
                            'job_screening_question_id' =>
                                $question->id,

                            'option' =>
                                $option,
                        ]);
                    }
                }
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Existing Workassist Logic
        |--------------------------------------------------------------------------
        */

        $workassistSyncStatus =
            null;

        if (
            $request->boolean(
                'publish_to_workassist'
            )
        ) {
            $recruiterMapping =
                $user
                    ->workassistRecruiterMapping()
                    ->first();

            if (
                ! $recruiterMapping
                ||
                ! $recruiterMapping
                    ->external_recruiter_id
                ||
                ! $recruiterMapping
                    ->external_auth_key
            ) {
                AtsJobMapping::create([
                    'organization_id' =>
                        $user->organization_id
                        ?? 1,

                    'ats_job_id' =>
                        $jobBasicDetail->id,

                    'external_platform' =>
                        'workassist',

                    'published_by' =>
                        $user->id,

                    'external_recruiter_id' =>
                        $recruiterMapping
                            ->external_recruiter_id
                        ?? null,

                    'sync_status' =>
                        'failed',

                    'sync_error' =>
                        'Workassist recruiter mapping or auth key not found.',
                ]);

                $workassistSyncStatus =
                    'failed';
            } else {
                $baseUrl =
                    rtrim(env('WORKASSIST_API_URL'), '/') . '/api/v1/ats/';

                $authKey =
                    $recruiterMapping
                        ->external_auth_key;

                $jobMapping =
                    AtsJobMapping::updateOrCreate(
                        [
                            'ats_job_id' =>
                                $jobBasicDetail->id,

                            'external_platform' =>
                                'workassist',
                        ],
                        [
                            'organization_id' =>
                                $user
                                    ->organization_id
                                ?? 1,

                            'external_job_id' =>
                                null,

                            'published_by' =>
                                $user->id,

                            'external_recruiter_id' =>
                                $recruiterMapping
                                    ->external_recruiter_id,

                            'sync_status' =>
                                'pending',

                            'sync_error' =>
                                null,
                        ]
                    );

                $basicResponse =
                    Http::withHeaders([
                        'authkey' =>
                            $authKey,

                        'Accept' =>
                            'application/json',
                    ])->post(
                        $baseUrl .
                        'job/basic-details-store',
                        [
                            'job_title' =>
                                $request
                                    ->job_title,

                            'slug' =>
                                $jobBasicDetail
                                    ->slug,

                            'idempotency_key' =>
                                $duplicateJobFingerprint,

                            'industry_id' =>
                                $request
                                    ->industry_id,

                            'specialization_id' => $request->input('specialization_id'),

                            'industry_other' =>
                                $request
                                    ->industry_other,

                            'functional_area_id' =>
                                $request
                                    ->functional_area_id,

                            'functional_area_other' =>
                                $request
                                    ->functional_area_other,

                            'min_experience_id' =>
                                $request
                                    ->min_experience_id,

                            'max_experience_id' =>
                                $request
                                    ->max_experience_id,

                            'ctc_type' =>
                                $request
                                    ->ctc_type,

                            'fixed_ctc' =>
                                $request
                                    ->fixed_ctc,

                            'min_ctc' =>
                                $request
                                    ->min_ctc,

                            'max_ctc' =>
                                $request
                                    ->max_ctc,

                            'job_post_platform' =>
                                'ats',

                            'status_id' =>
                                $request->boolean('isDraft') ? 24 : 25,

                            'admin_status_id' =>
                                $request->boolean('isDraft') ? 24 : 25,

                            'isDraft' =>
                                $request->boolean('isDraft'),

                            'educational_qualification_id' =>
                                $request
                                    ->educational_qualification_id,

                            'qualification_other' =>
                                $request
                                    ->qualification_other,

                            'num_open_position' =>
                                $request
                                    ->num_open_position,

                            'job_location_id' =>
                                $request
                                    ->job_location_id,

                            'preferred_skill_id' =>
                                $request
                                    ->preferred_skill_id,

                            'skills_other' =>
                                $request
                                    ->skills_other,

                            'work_level_competency_id' =>
                                $request
                                    ->work_level_competency_id,

                            'core_competency_id' =>
                                $request
                                    ->core_competency_id,

                            'leadership_competency_id' =>
                                $request
                                    ->leadership_competency_id,

                            'role_specific' =>
                                $request
                                    ->role_specific,
                        ]
                    );

                $basicData =
                    $basicResponse->json();

                if (
                    ($basicData['status'] ?? null)
                    != 200
                ) {
                    $jobMapping->update([
                        'sync_status' =>
                            'failed',

                        'sync_error' =>
                            $basicResponse
                                ->body(),
                    ]);

                    $workassistSyncStatus =
                        'failed';
                } else {
                    $workassistJobId =
                        $basicData['data'][0]['id']
                        ??
                        $basicData['data']['id']
                        ??
                        $basicData['data']['job_id']
                        ??
                        null;

                    $primaryResponse =
                        Http::withHeaders([
                            'authkey' =>
                                $authKey,

                            'Accept' =>
                                'application/json',
                        ])->post(
                            $baseUrl .
                            'job/primary-responsibility-details-store',
                            [
                                'job_basic_detail_id' =>
                                    $workassistJobId,

                                'does_reveal_company_name' =>
                                    $request
                                        ->does_reveal_company_name,

                                'display_company_name' =>
                                    $request
                                        ->display_company_name,

                                'primary_responsibilty' =>
                                    $request
                                        ->primary_responsibilty,

                                'job_description' =>
                                    $request
                                        ->job_description,

                                'internship_type' =>
                                    $request
                                        ->internship_type,

                                'internship_duration' =>
                                    $request
                                        ->internship_duration,

                                'preferred_shift_id' =>
                                    $request
                                        ->preferred_shift_id,

                                'job_type_id' =>
                                    $request
                                        ->job_type_id,

                                'work_place_id' =>
                                    $request
                                        ->work_place_id,

                                'preferred_gender_id' =>
                                    $request
                                        ->preferred_gender_id,
                            ]
                        );

                    $primaryData =
                        $primaryResponse->json();

                    if (
                        ($primaryData['status'] ?? null)
                        != 200
                    ) {
                        $jobMapping->update([
                            'external_job_id' =>
                                $workassistJobId,

                            'sync_status' =>
                                'failed',

                            'sync_error' =>
                                $primaryResponse
                                    ->body(),
                        ]);

                        $workassistSyncStatus =
                            'failed';
                    } else {
                        $workassistPrimaryId =
                            $primaryData['data']['id']
                            ??
                            $primaryData['data'][
                                'primary_responsibility_detail_id'
                            ]
                            ??
                            null;

                        if (
                            ! empty(
                                $request
                                    ->questionnaire
                            )
                        ) {
                            $questionnaireResponse =
                                Http::withHeaders([
                                    'authkey' =>
                                        $authKey,

                                    'Accept' =>
                                        'application/json',
                                ])->post(
                                    $baseUrl .
                                    'job/questionnaire-store',
                                    [
                                        'primary_responsibility_detail_id' =>
                                            $workassistPrimaryId,

                                        'questionnaire' =>
                                            $request
                                                ->questionnaire,
                                    ]
                                );

                            $questionnaireData =
                                $questionnaireResponse
                                    ->json();

                            if (
                                ($questionnaireData[
                                    'status'
                                ] ?? null)
                                != 200
                            ) {
                                $jobMapping->update([
                                    'external_job_id' =>
                                        $workassistJobId,

                                    'sync_status' =>
                                        'failed',

                                    'sync_error' =>
                                        $questionnaireResponse
                                            ->body(),
                                ]);

                                $workassistSyncStatus =
                                    'failed';
                            } else {
                                $jobMapping->update([
                                    'external_job_id' =>
                                        $workassistJobId,

                                    'sync_status' =>
                                        'published',

                                    'sync_error' =>
                                        null,

                                    'published_at' =>
                                        now(),
                                ]);

                                $workassistSyncStatus =
                                    'published';
                            }
                        } else {
                            $jobMapping->update([
                                'external_job_id' =>
                                    $workassistJobId,

                                'sync_status' =>
                                    'published',

                                'sync_error' =>
                                    null,

                                'published_at' =>
                                    now(),
                            ]);

                            $workassistSyncStatus =
                                'published';
                        }
                    }
                }
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Pipeline Mapping
        |--------------------------------------------------------------------------
        */

        if ($request->filled('pipeline_id')) {
            $pipelineJobSource = $jobSource;

            /*
            | ATS Job Only Flow - Commented
            |
            | $pipelineJobSource =
            |     $request->boolean('publish_to_workassist')
            |         ? 'ats_posted_workassist_job'
            |         : 'ats_jobs_only';
            */

            $pipelineExternalJobId =
                AtsJobMapping::query()
                    ->where(
                        'ats_job_id',
                        $jobBasicDetail->id
                    )
                    ->where(
                        'external_platform',
                        'workassist'
                    )
                    ->value('external_job_id');

            JobPipelineMapping::where(
                    'job_id',
                    $jobBasicDetail->id
                )
                ->whereIn(
                    'job_source',
                    [
                        'ats_jobs_only',
                        'ats_posted_workassist_job',
                    ]
                )
                ->where(
                    'job_source',
                    '!=',
                    $pipelineJobSource
                )
                ->delete();

            JobPipelineMapping::updateOrCreate(
                [
                    'job_source' =>
                        $pipelineJobSource,

                    'job_id' =>
                        $jobBasicDetail->id,
                ],
                [
                    'organization_id' =>
                        $user->organization_id
                        ?? 1,

                    'created_by' =>
                        $user->id,

                    'external_job_id' =>
                        $pipelineExternalJobId,

                    'pipeline_id' =>
                        $request->pipeline_id,

                    'status' =>
                        'active',
                ]
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Existing Response - UNCHANGED
        |--------------------------------------------------------------------------
        */

        DB::commit();

        $auditCreatedJob =
            $this->buildJobAuditSnapshot(
                $jobBasicDetail
            );

        AuditLogService::log(
            module: 'jobs',
            entityType: 'job',
            entityId: $jobBasicDetail->id,
            action: 'created',
            actor: $request->user(),
            data: [
                'job' => [
                    'ats_job_id' =>
                        $jobBasicDetail->id,

                    'workassist_job_id' =>
                        data_get(
                            $auditCreatedJob,
                            'workassist_mapping.external_job_id'
                        ),

                    'job_title' =>
                        $jobBasicDetail->job_title,

                    'recruiter_id' =>
                        $jobBasicDetail->recruiter_id,

                    'job_source' =>
                        $jobSource,
                ],

                'snapshot' =>
                    $auditCreatedJob,
            ],
            organizationId:
                $request->user()->organization_id
                ?? 1
        );

        $this->sendJobApprovalNotification(
            job:
                $jobBasicDetail,

            type:
                'job_approval_requested',

            title:
                'Job Approval Requested',

            message:
                $jobBasicDetail->job_title .
                ' has been submitted for job approval.',

            actor:
                $request->user()
        );

        if ($duplicateJobCacheKey) {
            Cache::put(
                $duplicateJobCacheKey,
                $jobBasicDetail->id,
                now()->addSeconds(60)
            );
        }

        if ($duplicateJobLock) {
            $duplicateJobLock->release();
        }

        return response()->json(
            data_res(
                200,
                'Job created successfully',
                [
                    'job_id' =>
                        $jobBasicDetail->id,

                    'primary_responsibility_detail_id' =>
                        $jobPrimaryResponsibilityDetail
                            ->id,

                    'job_source' =>
                        $jobSource,

                    /*
                    | ATS Job Only Response Flow - Commented
                    |
                    | 'job_source' =>
                    |     $request->boolean(
                    |         'publish_to_workassist'
                    |     )
                    |         ? 'ats_posted_workassist_job'
                    |         : 'ats_jobs_only',
                    */

                    'publish_to_workassist' =>
                        $request->boolean(
                            'publish_to_workassist'
                        ),

                    'workassist_sync_status' =>
                        $workassistSyncStatus,
                ]
            ),
            200
        );

    } catch (Exception $e) {
        DB::rollBack();

        if ($duplicateJobLock) {
            $duplicateJobLock->release();
        }

        Log::error(
            'Job create error: ' .
            $e->getMessage()
        );

        return response()->json(
            data_res(
                500,
                Config::get(
                    'api_messages.went_wrong'
                ),
                null
            ),
            500
        );
    }
}

public function job_update(Request $request, $id)
{
    if ($request->boolean('publish_to_workassist')) {
        $request->merge(['publish_to_workassist' => true, 'is_published_ats' => false]);
        $jobSource = 'ats_posted_workassist_job';
    } elseif ($request->boolean('is_published_ats')) {
        $request->merge(['publish_to_workassist' => false, 'is_published_ats' => true]);
        $jobSource = 'ats_jobs_only';
    } else {
        return response()->json(data_res(422, 'Job source is missing.', null), 422);
    }

    try {
        /*
        |--------------------------------------------------------------------------
        | Job ID Required For Update
        |--------------------------------------------------------------------------
        | Update must never continue without the existing ATS job ID.
        */

        if (empty($id) || ! is_numeric($id) || (int) $id <= 0) {
            return response()->json(
                data_res(
                    422,
                    'Job id is required for update.',
                    null
                ),
                422
            );
        }

        $actor = $request->user();

        $isSuperAdmin =
            (int) $actor->id === 1
            ||
            $actor->hasRole('super-admin');

        $jobBasicDetailQuery =
            JobBasicDetail::where(
                'id',
                $id
            );

        if ($isSuperAdmin) {
            $visibleUserIds =
                method_exists(
                    $actor,
                    'visibleUserIds'
                )
                    ? $actor->visibleUserIds()
                    : [$actor->id];

            $jobBasicDetailQuery
                ->whereIn(
                    'recruiter_id',
                    ! empty($visibleUserIds)
                        ? $visibleUserIds
                        : [-1]
                );
        } else {
            $jobBasicDetailQuery
                ->where(
                    'recruiter_id',
                    $actor->id
                );
        }

        $jobBasicDetail =
            $jobBasicDetailQuery
                ->first();

        if (! $jobBasicDetail) {
            return response()->json(
                data_res(
                    404,
                    'Job not found',
                    null
                ),
                404
            );
        }

        $user =
            User::query()
                ->where(
                    'id',
                    $jobBasicDetail->recruiter_id
                )
                ->first();

        if (! $user) {
            return response()->json(
                data_res(
                    404,
                    'Job owner not found',
                    null
                ),
                404
            );
        }

        $auditBeforeUpdate =
            $this->buildJobAuditSnapshot(
                $jobBasicDetail
            );

        $recruiterMapping = $user
            ->workassistRecruiterMapping()
            ->first();

        /*
        |--------------------------------------------------------------------------
        | Existing Workassist Job Mapping Required For Update
        |--------------------------------------------------------------------------
        | job_update() is strictly an update flow. The existing Workassist job ID
        | must already be available in ats_job_mappings. If it is missing, stop
        | here so Workassist basic-details-store can never create a new job.
        */

        $existingWorkassistJobMapping =
            AtsJobMapping::query()
                ->where(
                    'ats_job_id',
                    $jobBasicDetail->id
                )
                ->where(
                    'external_platform',
                    'workassist'
                )
                ->whereNotNull(
                    'external_job_id'
                )
                ->first();

        // Existing mapping determines whether this is a Workassist-synced job.
        // ATS-only jobs update locally without calling Workassist.
        $shouldUpdateWorkassist = $jobSource === 'ats_posted_workassist_job';

        // Preserve existing job identity; source conversion is not an edit.
        if ($shouldUpdateWorkassist !== (bool) $existingWorkassistJobMapping) {
            return response()->json(data_res(422, 'Job source does not match the existing job.', null), 422);
        }

        if ($shouldUpdateWorkassist) {
        if (
            ! $recruiterMapping ||
            ! $recruiterMapping->external_recruiter_id ||
            ! $recruiterMapping->external_auth_key
        ) {
            return response()->json(
                data_res(
                    403,
                    'Not allowed to update job. First register as recruiter in Workassist.',
                    null
                ),
                403
            );
        }

        if (! $recruiterMapping->is_active) {
            return response()->json(
                data_res(
                    403,
                    'Your Workassist account is not active. Contact admin to post job.',
                    null
                ),
                403
            );
        }
        }

        $validator = Validator::make(
            $request->all(),
            [
                'specialization_id' => 'nullable|integer|exists:ats_master_entities,id',
                'min_experience_id' =>
                    'required|exists:ats_master_range_entities,id',

                'max_experience_id' =>
                    'required|exists:ats_master_range_entities,id',

                'ctc_type' =>
                    'nullable|numeric|in:0,1,2,3',

                'fixed_ctc' =>
                    in_array(
                        $request->ctc_type,
                        [1, 3]
                    )
                        ? 'required|numeric|min:100000'
                        : 'nullable|numeric',

                'min_ctc' =>
                    $request->ctc_type == 2
                        ? 'required|numeric|min:100000'
                        : 'nullable|numeric',

                'max_ctc' =>
                    $request->ctc_type == 2
                        ? 'required|numeric|min:100000'
                        : 'nullable|numeric',

                'educational_qualification_id' =>
                    'required|exists:ats_master_entities,id',

                'qualification_other' =>
                    $request->educational_qualification_id == '1991'
                        ? 'required|string'
                        : 'nullable|string',

                'num_open_position' =>
                    'nullable|numeric',

                'job_location_id' =>
                    'required|array',

                'job_location_id.*' =>
                    'numeric',

                'preferred_skill_id' =>
                    'required|array',

                'preferred_skill_id.*' =>
                    'numeric',

                'skills_other' =>
                    'nullable|string',

                'work_level_competency_id' =>
                    'required|exists:ats_master_work_level_competency,id',

                'core_competency_id' =>
                    'required|array',

                'core_competency_id.*' =>
                    'numeric',

                'leadership_competency_id' =>
                    'required|array',

                'leadership_competency_id.*' =>
                    'numeric',

                'role_specific' =>
                    'nullable|array',

                'role_specific.*' =>
                    'string',

                'does_reveal_company_name' =>
                    'required|numeric|in:1,2',

                'display_company_name' =>
                    'required|string',

                'primary_responsibilty' =>
                    'required|string|max:500',

                'job_description' =>
                    'required|string|max:5000',

                'internship_type' =>
                    'nullable|string',

                'internship_duration' =>
                    'nullable|string',

                'preferred_shift_id' =>
                    'nullable|array',

                'job_type_id' =>
                    'required|array',

                'work_place_id' =>
                    'nullable|array',

                'preferred_gender_id' =>
                    'nullable|array',

                'questionnaire' =>
                    'nullable|array',

                'publish_language' =>
                    'required|string',

                'publish_to_workassist' =>
                    'nullable|boolean',

                /*
                |--------------------------------------------------------------------------
                | Pipeline
                |--------------------------------------------------------------------------
                */

                'pipeline_id' =>
                    'nullable|integer|exists:ats_pipelines,id',

                /*
                |--------------------------------------------------------------------------
                | Company Module
                |--------------------------------------------------------------------------
                */

                'company_id' =>
                    'nullable|integer|exists:ats_companies,id',

                'primary_hr_contact_id' =>
                    $request->filled('company_id')
                        ? 'required|integer|exists:ats_company_hr_contacts,id'
                        : 'nullable|integer|exists:ats_company_hr_contacts,id',

                'external_hr_contact_id' =>
                    $request->filled('company_id')
                        ? 'required|integer|exists:ats_company_hr_contacts,id'
                        : 'nullable|integer|exists:ats_company_hr_contacts,id',

                /*
                |--------------------------------------------------------------------------
                | Visibility
                |--------------------------------------------------------------------------
                */

                'visibility_type' =>
                    $request->filled('company_id')
                        ? 'required|in:all,selected'
                        : 'nullable|in:all,selected',

                'visibility_user_ids' =>
                    $request->filled('company_id') &&
                    $request->visibility_type === 'selected'
                        ? 'required|array|min:1'
                        : 'nullable|array',

                'visibility_user_ids.*' =>
                    'integer|distinct|exists:users,id',

                /*
                |--------------------------------------------------------------------------
                | Internal Recruiter Responsibilities
                |--------------------------------------------------------------------------
                */

                'internal_recruiter_responsibilities' =>
                    'nullable|array',

                'internal_recruiter_responsibilities.*.user_id' =>
                    'required|integer|distinct|exists:users,id',

                'internal_recruiter_responsibilities.*.job_approval' =>
                    'required|boolean',

                'internal_recruiter_responsibilities.*.sourcing' =>
                    'required|boolean',

                'internal_recruiter_responsibilities.*.cv_approval' =>
                    'required|boolean',
            ]
        );

        $validator->after(
            function ($validator) use ($request) {

                /*
                |--------------------------------------------------------------------------
                | Existing Validations
                |--------------------------------------------------------------------------
                */

                if (
                    $request->ctc_type == 2 &&
                    $request->max_ctc <
                        $request->min_ctc
                ) {
                    $validator
                        ->errors()
                        ->add(
                            'max_ctc',
                            'Max CTC must be greater than or equal to Min CTC.'
                        );
                }

                if (
                    in_array(
                        '1987',
                        $request->preferred_skill_id ?? []
                    ) &&
                    empty(
                        $request->skills_other
                    )
                ) {
                    $validator
                        ->errors()
                        ->add(
                            'skills_other',
                            'Skills other is required.'
                        );
                }

                /*
                |--------------------------------------------------------------------------
                | Pipeline Must Be Active And Belong To Same Organization
                |--------------------------------------------------------------------------
                */

                if (
                    $request->filled('pipeline_id')
                    &&
                    $request->user()
                ) {
                    $pipelineExists =
                        Pipeline::query()
                            ->where(
                                'id',
                                $request->pipeline_id
                            )
                            ->where(
                                'organization_id',
                                $request
                                    ->user()
                                    ->organization_id
                            )
                            ->where(
                                'status',
                                'active'
                            )
                            ->exists();

                    if (! $pipelineExists) {
                        $validator
                            ->errors()
                            ->add(
                                'pipeline_id',
                                'Selected pipeline is not active or does not belong to your organization.'
                            );
                    }
                }

                /*
                |--------------------------------------------------------------------------
                | Company Active Validation
                |--------------------------------------------------------------------------
                */

                if (
                    $request->filled(
                        'company_id'
                    )
                ) {
                    $companyExists =
                        AtsCompany::query()
                            ->where(
                                'id',
                                $request->company_id
                            )
                            ->where(
                                'status',
                                'active'
                            )
                            ->exists();

                    if (! $companyExists) {
                        $validator
                            ->errors()
                            ->add(
                                'company_id',
                                'Selected company is not active.'
                            );
                    }
                }

                /*
                |--------------------------------------------------------------------------
                | Primary HR Validation
                |--------------------------------------------------------------------------
                */

                if (
                    $request->filled(
                        'company_id'
                    ) &&
                    $request->filled(
                        'primary_hr_contact_id'
                    )
                ) {
                    $primaryHrExists =
                        AtsCompanyHrContact::query()
                            ->where(
                                'id',
                                $request
                                    ->primary_hr_contact_id
                            )
                            ->where(
                                'company_id',
                                $request->company_id
                            )
                            ->where(
                                'is_primary',
                                true
                            )
                            ->where(
                                'status',
                                'active'
                            )
                            ->exists();

                    if (! $primaryHrExists) {
                        $validator
                            ->errors()
                            ->add(
                                'primary_hr_contact_id',
                                'Selected primary recruiter is not the active primary HR of the selected company.'
                            );
                    }
                }

                /*
                |--------------------------------------------------------------------------
                | External HR Validation
                |--------------------------------------------------------------------------
                */

                if (
                    $request->filled(
                        'company_id'
                    ) &&
                    $request->filled(
                        'external_hr_contact_id'
                    )
                ) {
                    $externalHrExists =
                        AtsCompanyHrContact::query()
                            ->where(
                                'id',
                                $request
                                    ->external_hr_contact_id
                            )
                            ->where(
                                'company_id',
                                $request->company_id
                            )
                            ->where(
                                'status',
                                'active'
                            )
                            ->exists();

                    if (! $externalHrExists) {
                        $validator
                            ->errors()
                            ->add(
                                'external_hr_contact_id',
                                'Selected external recruiter does not belong to the selected company.'
                            );
                    }
                }

                /*
                |--------------------------------------------------------------------------
                | Selected Visibility Users Validation
                |--------------------------------------------------------------------------
                */

                if (
                    $request->filled('company_id')
                    &&
                    $request->visibility_type ===
                    'selected'
                ) {
                    $requestedVisibilityIds =
                        collect(
                            $request
                                ->visibility_user_ids
                            ?? []
                        )
                            ->map(
                                fn ($userId) =>
                                    (int) $userId
                            )
                            ->filter()
                            ->unique()
                            ->values();

                    if (
                        $requestedVisibilityIds
                            ->isEmpty()
                    ) {
                        $validator
                            ->errors()
                            ->add(
                                'visibility_user_ids',
                                'Please select at least one internal recruiter for selected visibility.'
                            );
                    } elseif (
                        $request->user()
                    ) {
                        $validVisibilityIds =
                            User::query()
                                ->where(
                                    'organization_id',
                                    $request
                                        ->user()
                                        ->organization_id
                                )
                                ->whereIn(
                                    'id',
                                    $requestedVisibilityIds
                                        ->all()
                                )
                                ->pluck('id')
                                ->map(
                                    fn ($userId) =>
                                        (int) $userId
                                )
                                ->values();

                        $invalidVisibilityIds =
                            $requestedVisibilityIds
                                ->diff(
                                    $validVisibilityIds
                                )
                                ->values();

                        if (
                            $invalidVisibilityIds
                                ->isNotEmpty()
                        ) {
                            $validator
                                ->errors()
                                ->add(
                                    'visibility_user_ids',
                                    'One or more selected visibility users are not valid ATS internal users.'
                                );
                        }
                    }
                }

                /*
                |--------------------------------------------------------------------------
                | Internal Recruiter Responsibility Validation
                |--------------------------------------------------------------------------
                |
                | Responsibility users do not need to be company internal owners
                | or pre-mapped with the selected HR.
                |
                | They must only be valid ATS internal users of the same organization.
                |
                | Company internal owners are managed independently at company level.
                | Job create/update will not add, remove, or sync company owners.
                |
                */

                if (
                    $request->filled('company_id')
                    &&
                    is_array(
                        $request
                            ->internal_recruiter_responsibilities
                    )
                    &&
                    $request->user()
                ) {
                    $requestedInternalRecruiterIds =
                        collect(
                            $request
                                ->internal_recruiter_responsibilities
                        )
                            ->pluck(
                                'user_id'
                            )
                            ->filter()
                            ->map(
                                fn ($userId) =>
                                    (int) $userId
                            )
                            ->unique()
                            ->values();

                    $validInternalRecruiterIds =
                        User::query()
                            ->where(
                                'organization_id',
                                $request->user()->organization_id
                            )
                            ->whereIn(
                                'id',
                                $requestedInternalRecruiterIds->all()
                            )
                            ->pluck('id')
                            ->map(
                                fn ($userId) =>
                                    (int) $userId
                            )
                            ->values();

                    $invalidInternalRecruiterIds =
                        $requestedInternalRecruiterIds
                            ->diff(
                                $validInternalRecruiterIds
                            )
                            ->values();

                    if (
                        $invalidInternalRecruiterIds
                            ->isNotEmpty()
                    ) {
                        $validator
                            ->errors()
                            ->add(
                                'internal_recruiter_responsibilities',
                                'One or more internal recruiters are not valid ATS internal users of your organization.'
                            );
                    }
                }
            }
        );

        if ($validator->fails()) {
            return response()->json(
                data_res(
                    201,
                    Config::get(
                        'api_messages.invalid'
                    ),
                    $validator->errors()
                ),
                201
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Existing Job Update
        |--------------------------------------------------------------------------
        */

        $jobBasicDetail->update([
            'is_published' => (int) $jobBasicDetail->is_published === 3 || (int) $jobBasicDetail->status_id === 26 ? 3 : 2,

            'job_title' =>
                $request->job_title,

            'industry_id' =>
                $request->industry_id,

            'specialization_id' =>
                $request->input('specialization_id'),

            'functional_area_id' =>
                $request
                    ->functional_area_id,

            'min_experience_id' =>
                $request
                    ->min_experience_id,

            'max_experience_id' =>
                $request
                    ->max_experience_id,

            'ctc_type' =>
                $request->ctc_type,

            'fixed_ctc' =>
                $request->fixed_ctc,

            'min_ctc' =>
                $request->min_ctc,

            'max_ctc' =>
                $request->max_ctc,

            'educational_qualification_id' =>
                $request
                    ->educational_qualification_id,

            'num_open_position' =>
                $request
                    ->num_open_position,

            'industry_other' =>
                $request
                    ->industry_other,

            'qualification_other' =>
                $request
                    ->qualification_other,

            'functional_area_other' =>
                $request
                    ->functional_area_other,

            'skills_other' =>
                $request->skills_other,

            'publish_language' =>
                $request
                    ->publish_language,

            'status_id' =>
                $request->boolean('isDraft') ? 24 : 25,

            'admin_status_id' =>
                $request->boolean('isDraft') ? 24 : 25,

            /*
            |--------------------------------------------------------------------------
            | ATS Job Only Status Flow - Commented
            |--------------------------------------------------------------------------
            | 'status_id' =>
            |     $request->boolean(
            |         'publish_to_workassist'
            |     )
            |         ? 25
            |         : 26,
            |
            | 'admin_status_id' =>
            |     $request->boolean(
            |         'publish_to_workassist'
            |     )
            |         ? 25
            |         : 26,
            */
        ]);

        /*
        |--------------------------------------------------------------------------
        | Company Module Update
        |--------------------------------------------------------------------------
        */

        if ($request->filled('company_id')) {
            AtsJobCompanyDetail::updateOrCreate(
                [
                    'job_basic_detail_id' =>
                        $jobBasicDetail->id,
                ],
                [
                    'company_id' =>
                        $request->company_id,

                    'primary_hr_contact_id' =>
                        $request
                            ->primary_hr_contact_id,

                    'external_hr_contact_id' =>
                        $request
                            ->external_hr_contact_id,

                    'visibility_type' =>
                        $request
                            ->visibility_type,
                ]
            );

            /*
            |--------------------------------------------------------------------------
            | Visibility Update
            |--------------------------------------------------------------------------
            |
            | CASE 1: selected
            |
            | Selected IDs will replace all previously saved IDs.
            |
            | CASE 2: all
            |
            | All previously saved visibility IDs will be removed.
            | No user IDs will remain in ats_job_visibility_users.
            |
            */

            if (
                $request->visibility_type ===
                'selected'
            ) {
                $visibilityUserIds =
                    collect(
                        $request
                            ->visibility_user_ids
                        ?? []
                    )
                        ->map(
                            fn ($userId) =>
                                (int) $userId
                        )
                        ->filter()
                        ->unique()
                        ->values()
                        ->all();

                /*
                 * sync() automatically:
                 *
                 * - inserts new IDs
                 * - keeps existing selected IDs
                 * - removes IDs not present anymore
                 */

                $jobBasicDetail
                    ->visibilityUsers()
                    ->sync(
                        $visibilityUserIds
                    );
            } else {
                /*
                |--------------------------------------------------------------------------
                | Visibility = ALL
                |--------------------------------------------------------------------------
                |
                | Remove every previously selected visibility user
                | related to this job.
                |
                | Result:
                |
                | ats_job_visibility_users
                | → no row for this job.
                |
                */

                $jobBasicDetail
                    ->visibilityUsers()
                    ->sync([]);
            }

            /*
            |--------------------------------------------------------------------------
            | Internal Recruiter Responsibilities Update
            |--------------------------------------------------------------------------
            */

            AtsJobInternalRecruiterResponsibility::where(
                'job_basic_detail_id',
                $jobBasicDetail->id
            )->delete();

            foreach (
                $request->input(
                    'internal_recruiter_responsibilities',
                    []
                )
                as $responsibility
            ) {
                AtsJobInternalRecruiterResponsibility::create([
                    'job_basic_detail_id' =>
                        $jobBasicDetail->id,

                    'user_id' =>
                        $responsibility[
                            'user_id'
                        ],

                    'job_approval' =>
                        $responsibility[
                            'job_approval'
                        ],

                    'sourcing' =>
                        $responsibility[
                            'sourcing'
                        ],

                    'cv_approval' =>
                        $responsibility[
                            'cv_approval'
                        ],
                ]);
            }

        } else {
            AtsJobCompanyDetail::where(
                'job_basic_detail_id',
                $jobBasicDetail->id
            )->delete();

            $jobBasicDetail
                ->visibilityUsers()
                ->sync([]);

            AtsJobInternalRecruiterResponsibility::where(
                'job_basic_detail_id',
                $jobBasicDetail->id
            )->delete();
        }

        /*
        |--------------------------------------------------------------------------
        | Existing Relations
        |--------------------------------------------------------------------------
        */

        $jobBasicDetail
            ->jobLocation()
            ->sync(
                $request
                    ->job_location_id
            );

        $jobBasicDetail
            ->preferredSkill()
            ->sync(
                $request
                    ->preferred_skill_id
            );

        JobWorkLevel::updateOrCreate(
            [
                'job_basic_detail_id' =>
                    $jobBasicDetail->id,
            ],
            [
                'work_level_competency_id' =>
                    $request
                        ->work_level_competency_id,
            ]
        );

        $jobBasicDetail
            ->coreCompetency()
            ->sync(
                $request
                    ->core_competency_id
            );

        $jobBasicDetail
            ->leadershipCompetency()
            ->sync(
                $request
                    ->leadership_competency_id
            );

        JobRoleSpecific::where(
            'job_basic_detail_id',
            $jobBasicDetail->id
        )->delete();

        foreach (
            $request->role_specific ?? []
            as $roleSpecific
        ) {
            JobRoleSpecific::create([
                'job_basic_detail_id' =>
                    $jobBasicDetail->id,

                'role_specific' =>
                    $roleSpecific,
            ]);
        }

        /*
        |--------------------------------------------------------------------------
        | Existing Primary Responsibility
        |--------------------------------------------------------------------------
        */

        $primary =
            JobPrimaryResponsibilityDetail::updateOrCreate(
                [
                    'job_basic_detail_id' =>
                        $jobBasicDetail->id,
                ],
                [
                    'does_reveal_company_name' =>
                        $request
                            ->does_reveal_company_name,

                    'display_company_name' =>
                        $request
                            ->display_company_name,

                    'primary_responsibilty' =>
                        $request
                            ->primary_responsibilty,

                    'job_description' =>
                        $request
                            ->job_description,

                    'internship_type' =>
                        $request
                            ->internship_type,

                    'internship_duration' =>
                        $request
                            ->internship_duration,
                ]
            );

        $primary
            ->preferredShift()
            ->sync(
                $request
                    ->preferred_shift_id
                ?? []
            );

        $primary
            ->jobType()
            ->sync(
                $request
                    ->job_type_id
            );

        $primary
            ->WorkPlaceType()
            ->sync(
                $request
                    ->work_place_id
                ?? []
            );

        $primary
            ->preferredGender()
            ->sync(
                $request
                    ->preferred_gender_id
                ?? []
            );

        /*
        |--------------------------------------------------------------------------
        | Existing Questionnaire
        |--------------------------------------------------------------------------
        */

        JobScreeningQuestion::where(
            'primary_responsibility_detail_id',
            $primary->id
        )->delete();

        if ($request->questionnaire) {
            foreach (
                $request->questionnaire
                as $questionData
            ) {
                $question =
                    JobScreeningQuestion::create([
                        'primary_responsibility_detail_id' =>
                            $primary->id,

                        'question' =>
                            $questionData[
                                'question'
                            ],

                        'is_mandate' =>
                            $questionData[
                                'is_mandate'
                            ],

                        'type' =>
                            $questionData[
                                'type'
                            ],

                        'master_question_id' =>
                            $questionData[
                                'master_question_id'
                            ]
                            ?? null,
                    ]);

                if (
                    ! empty(
                        $questionData[
                            'options'
                        ]
                    )
                ) {
                    foreach (
                        $questionData[
                            'options'
                        ] ?? []
                        as $option
                    ) {
                        JobScreeningOption::create([
                            'job_screening_question_id' =>
                                $question->id,

                            'option' =>
                                $option,
                        ]);
                    }
                }
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Existing Workassist Logic
        |--------------------------------------------------------------------------
        */

        $workassistSyncStatus =
            null;

        if ($shouldUpdateWorkassist) {
            $recruiterMapping =
                $user
                    ->workassistRecruiterMapping()
                    ->first();

            if (
                ! $recruiterMapping ||
                ! $recruiterMapping
                    ->external_recruiter_id ||
                ! $recruiterMapping
                    ->external_auth_key
            ) {
                AtsJobMapping::updateOrCreate(
                    [
                        'ats_job_id' =>
                            $jobBasicDetail->id,

                        'external_platform' =>
                            'workassist',
                    ],
                    [
                        'organization_id' =>
                            $user->organization_id
                            ?? 1,

                        'external_job_id' =>
                            null,

                        'published_by' =>
                            $user->id,

                        'external_recruiter_id' =>
                            $recruiterMapping
                                ->external_recruiter_id
                            ?? null,

                        'sync_status' =>
                            'failed',

                        'sync_error' =>
                            'Workassist recruiter mapping or auth key not found.',
                    ]
                );

                $workassistSyncStatus =
                    'failed';
            } else {
                $baseUrl =
                    rtrim(env('WORKASSIST_API_URL'), '/') . '/api/v1/ats/';

                $authKey =
                    $recruiterMapping
                        ->external_auth_key;

                $jobMapping =
                    AtsJobMapping::updateOrCreate(
                        [
                            'ats_job_id' =>
                                $jobBasicDetail->id,

                            'external_platform' =>
                                'workassist',
                        ],
                        [
                            'organization_id' =>
                                $user
                                    ->organization_id
                                ?? 1,

                            'external_job_id' =>
                                $existingWorkassistJobMapping
                                    ->external_job_id,

                            'published_by' =>
                                $user->id,

                            'external_recruiter_id' =>
                                $recruiterMapping
                                    ->external_recruiter_id,

                            'sync_status' =>
                                'pending',

                            'sync_error' =>
                                null,
                        ]
                    );

                $externalJobId =
                    $existingWorkassistJobMapping
                        ->external_job_id;

                $basicPayload = [
                    'id' =>
                        $externalJobId,

                    'isDraft' =>
                        $request->boolean('isDraft'),

                    'job_title' =>
                        $request
                            ->job_title,

                    'slug' =>
                        $jobBasicDetail
                            ->slug,

                    'industry_id' =>
                        $request
                            ->industry_id,

                    'specialization_id' => $request->input('specialization_id'),

                    'industry_other' =>
                        $request
                            ->industry_other,

                    'functional_area_id' =>
                        $request
                            ->functional_area_id,

                    'functional_area_other' =>
                        $request
                            ->functional_area_other,

                    'min_experience_id' =>
                        $request
                            ->min_experience_id,

                    'max_experience_id' =>
                        $request
                            ->max_experience_id,

                    'ctc_type' =>
                        $request
                            ->ctc_type,

                    'fixed_ctc' =>
                        $request
                            ->fixed_ctc,

                    'min_ctc' =>
                        $request
                            ->min_ctc,

                    'max_ctc' =>
                        $request
                            ->max_ctc,

                    'educational_qualification_id' =>
                        $request
                            ->educational_qualification_id,

                    'qualification_other' =>
                        $request
                            ->qualification_other,

                    'num_open_position' =>
                        $request
                            ->num_open_position,

                    'job_location_id' =>
                        $request
                            ->job_location_id,

                    'preferred_skill_id' =>
                        $request
                            ->preferred_skill_id,

                    'skills_other' =>
                        $request
                            ->skills_other,

                    'work_level_competency_id' =>
                        $request
                            ->work_level_competency_id,

                    'core_competency_id' =>
                        $request
                            ->core_competency_id,

                    'leadership_competency_id' =>
                        $request
                            ->leadership_competency_id,

                    'role_specific' =>
                        $request
                            ->role_specific,
                ];

                if (! $externalJobId) {
                    return response()->json(
                        data_res(
                            422,
                            'Unable to update job because Workassist job id is missing.',
                            [
                                'ats_job_id' =>
                                    $jobBasicDetail->id,

                                'workassist_job_id' =>
                                    null,
                            ]
                        ),
                        422
                    );
                }

                $basicResponse =
                    Http::withHeaders([
                        'authkey' =>
                            $authKey,

                        'Accept' =>
                            'application/json',
                    ])->post(
                        $baseUrl .
                        'job/basic-details-store',
                        $basicPayload
                    );

                $basicData =
                    $basicResponse
                        ->json();

                if (
                    ($basicData['status'] ?? null)
                    != 200
                ) {
                    $jobMapping->update([
                        'sync_status' =>
                            'failed',

                        'sync_error' =>
                            $basicResponse
                                ->body(),
                    ]);

                    $workassistSyncStatus =
                        'failed';
                } else {
                    $workassistJobId =
                        $basicData['data'][0]['id']
                        ??
                        $basicData['data']['id']
                        ??
                        $basicData['data']['job_id']
                        ??
                        $externalJobId;

                    $primaryResponse =
                        Http::withHeaders([
                            'authkey' =>
                                $authKey,

                            'Accept' =>
                                'application/json',
                        ])->post(
                            $baseUrl .
                            'job/primary-responsibility-details-store',
                            [
                                'job_basic_detail_id' =>
                                    $workassistJobId,

                                'does_reveal_company_name' =>
                                    $request
                                        ->does_reveal_company_name,

                                'display_company_name' =>
                                    $request
                                        ->display_company_name,

                                'primary_responsibilty' =>
                                    $request
                                        ->primary_responsibilty,

                                'job_description' =>
                                    $request
                                        ->job_description,

                                'internship_type' =>
                                    $request
                                        ->internship_type,

                                'internship_duration' =>
                                    $request
                                        ->internship_duration,

                                'preferred_shift_id' =>
                                    $request
                                        ->preferred_shift_id,

                                'job_type_id' =>
                                    $request
                                        ->job_type_id,

                                'work_place_id' =>
                                    $request
                                        ->work_place_id,

                                'preferred_gender_id' =>
                                    $request
                                        ->preferred_gender_id,
                            ]
                        );

                    $primaryData =
                        $primaryResponse
                            ->json();

                    if (
                        ($primaryData['status'] ?? null)
                        != 200
                    ) {
                        $jobMapping->update([
                            'external_job_id' =>
                                $workassistJobId,

                            'sync_status' =>
                                'failed',

                            'sync_error' =>
                                $primaryResponse
                                    ->body(),
                        ]);

                        $workassistSyncStatus =
                            'failed';
                    } else {
                        $workassistPrimaryId =
                            $primaryData['data']['id']
                            ??
                            $primaryData['data'][
                                'primary_responsibility_detail_id'
                            ]
                            ??
                            null;

                        if (
                            ! empty(
                                $request
                                    ->questionnaire
                            )
                        ) {
                            $questionnaireResponse =
                                Http::withHeaders([
                                    'authkey' =>
                                        $authKey,

                                    'Accept' =>
                                        'application/json',
                                ])->post(
                                    $baseUrl .
                                    'job/questionnaire-store',
                                    [
                                        'primary_responsibility_detail_id' =>
                                            $workassistPrimaryId,

                                        'questionnaire' =>
                                            $request
                                                ->questionnaire,
                                    ]
                                );

                            $questionnaireData =
                                $questionnaireResponse
                                    ->json();

                            if (
                                ($questionnaireData[
                                    'status'
                                ] ?? null)
                                != 200
                            ) {
                                $jobMapping->update([
                                    'external_job_id' =>
                                        $workassistJobId,

                                    'sync_status' =>
                                        'failed',

                                    'sync_error' =>
                                        $questionnaireResponse
                                            ->body(),
                                ]);

                                $workassistSyncStatus =
                                    'failed';
                            } else {
                                $jobMapping->update([
                                    'external_job_id' =>
                                        $workassistJobId,

                                    'sync_status' =>
                                        'published',

                                    'sync_error' =>
                                        null,

                                    'published_at' =>
                                        now(),
                                ]);

                                $workassistSyncStatus =
                                    'published';
                            }
                        } else {
                            $jobMapping->update([
                                'external_job_id' =>
                                    $workassistJobId,

                                'sync_status' =>
                                    'published',

                                'sync_error' =>
                                    null,

                                'published_at' =>
                                    now(),
                            ]);

                            $workassistSyncStatus =
                                'published';
                        }
                    }
                }
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Pipeline Mapping Update
        |--------------------------------------------------------------------------
        */

        if ($request->filled('pipeline_id')) {
            $pipelineJobSource = $shouldUpdateWorkassist
                ? 'ats_posted_workassist_job'
                : 'ats_jobs_only';

            /*
            | ATS Job Only Flow - Commented
            |
            | $pipelineJobSource =
            |     $request->boolean('publish_to_workassist')
            |         ? 'ats_posted_workassist_job'
            |         : 'ats_jobs_only';
            */

            $pipelineExternalJobId =
                AtsJobMapping::query()
                    ->where(
                        'ats_job_id',
                        $jobBasicDetail->id
                    )
                    ->where(
                        'external_platform',
                        'workassist'
                    )
                    ->value('external_job_id');

            JobPipelineMapping::where(
                    'job_id',
                    $jobBasicDetail->id
                )
                ->whereIn(
                    'job_source',
                    [
                        'ats_jobs_only',
                        'ats_posted_workassist_job',
                    ]
                )
                ->where(
                    'job_source',
                    '!=',
                    $pipelineJobSource
                )
                ->delete();

            JobPipelineMapping::updateOrCreate(
                [
                    'job_source' =>
                        $pipelineJobSource,

                    'job_id' =>
                        $jobBasicDetail->id,
                ],
                [
                    'organization_id' =>
                        $user->organization_id
                        ?? 1,

                    'created_by' =>
                        $user->id,

                    'external_job_id' =>
                        $pipelineExternalJobId,

                    'pipeline_id' =>
                        $request->pipeline_id,

                    'status' =>
                        'active',
                ]
            );
        } else {
            JobPipelineMapping::where(
                    'job_id',
                    $jobBasicDetail->id
                )
                ->whereIn(
                    'job_source',
                    [
                        'ats_jobs_only',
                        'ats_posted_workassist_job',
                    ]
                )
                ->delete();
        }

        $auditAfterUpdate =
            $this->buildJobAuditSnapshot(
                $jobBasicDetail->fresh()
            );

        $auditChangedFields =
            $this->buildAuditChangedFields(
                $auditBeforeUpdate,
                $auditAfterUpdate
            );

        if (! empty($auditChangedFields)) {
            AuditLogService::log(
                module: 'jobs',
                entityType: 'job',
                entityId: $jobBasicDetail->id,
                action: 'updated',
                actor: $actor,
                data: [
                    'job' => [
                        'ats_job_id' =>
                            $jobBasicDetail->id,

                        'workassist_job_id' =>
                            data_get(
                                $auditAfterUpdate,
                                'workassist_mapping.external_job_id'
                            ),

                        'job_title' =>
                            $jobBasicDetail->job_title,

                        'recruiter_id' =>
                            $jobBasicDetail->recruiter_id,

                        'job_source' =>
                            $jobSource,

                        'edited_on_behalf_of' =>
                            (int) $actor->id !==
                            (int) $jobBasicDetail->recruiter_id,
                    ],

                    'changed_fields' =>
                        $auditChangedFields,
                ],
                organizationId:
                    $actor->organization_id
                    ?? 1
            );

            $this->sendJobApprovalNotification(
                job:
                    $jobBasicDetail,

                type:
                    'job_updated_for_approval',

                title:
                    'Job Updated',

                message:
                    $jobBasicDetail->job_title .
                    ' has been updated.',

                actor:
                    $actor
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Existing Response - UNCHANGED
        |--------------------------------------------------------------------------
        */

        return response()->json(
            data_res(
                200,
                'Job updated successfully',
                [
                    'job_id' =>
                        $jobBasicDetail->id,

                    'job_source' =>
                        $shouldUpdateWorkassist
                            ? 'ats_posted_workassist_job'
                            : 'ats_jobs_only',

                    /*
                    | ATS Job Only Response Flow - Commented
                    |
                    | 'job_source' =>
                    |     $request->boolean(
                    |         'publish_to_workassist'
                    |     )
                    |         ? 'ats_posted_workassist_job'
                    |         : 'ats_jobs_only',
                    */

                    'publish_to_workassist' =>
                        $shouldUpdateWorkassist,

                    'workassist_sync_status' =>
                        $workassistSyncStatus,
                ]
            ),
            200
        );

    } catch (Exception $e) {
        Log::error(
            'Job update error: ' .
            $e->getMessage()
        );

        return response()->json(
            data_res(
                500,
                Config::get(
                    'api_messages.went_wrong'
                ),
                null
            ),
            500
        );
    }
}

// public function job_status_change(Request $request)
// {
//     try {
//         return DB::transaction(function () use ($request) {
//         $validator = Validator::make($request->all(), [
//             'id' => 'required|exists:ats_job_basic_details,id',
//             'status_id' => 'required|exists:ats_master_statuses,id',
//         ]);

//         if ($validator->fails()) {
//             return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
//         }

//         $visibleUserIds = $request->user()->visibleUserIds();

//         $job = JobBasicDetail::where('id', $request->id)
//             ->whereIn('recruiter_id', $visibleUserIds)
//             ->lockForUpdate()
//             ->first();

//         if (! $job) {
//             return response()->json(data_res(404, 'Job not found', null), 404);
//         }

//         if (in_array((int) $request->status_id, [26, 28, 31], true)
//             && app(\App\Services\Approvals\ApprovalQueryService::class)->hasActiveQueries(
//                 (int) (User::query()->whereKey($job->recruiter_id)->value('organization_id') ?? 1),
//                 'job', (int) $job->id
//             )) {
//             return response()->json(data_res(409, 'Approval process is restricted. Please close all active queries before approving or rejecting.', ['has_active_queries' => true]), 409);
//         }

//         $auditOldStatusId =
//             $job->status_id;

//         $mapping = AtsJobMapping::where('ats_job_id', $job->id)
//             ->where('external_platform', 'workassist')
//             ->whereNotNull('external_job_id')
//             ->first();

//         if ($mapping) {

//             $statusActionMap = [
//                 24 => 'Draft',
//                 25 => 'Under Review',
//                 26 => 'Active',
//                 28 => 'Rejected',
//                 29 => 'Inactive',
//                 30 => 'Expired',
//                 31 => 'Approved',
//                 32 => 'Repost',
//             ];

//             $statusId = (int) $request->status_id;

//             if (! isset($statusActionMap[$statusId])) {
//                 return response()->json(
//                     data_res(
//                         422,
//                         'Selected status is not supported for Workassist status update.',
//                         null
//                     ),
//                     422
//                 );
//             }

//             $actor = $request->user();
//             $actorMapping = AtsUserRecruiterMapping::query()
//                 ->where('organization_id', $actor->organization_id ?? 1)
//                 ->where('ats_user_id', $actor->id)
//                 ->where('external_platform', 'workassist')
//                 ->where('is_active', true)
//                 ->whereNotNull('external_recruiter_id')
//                 ->first();

//             if (! $actorMapping || (int) $actorMapping->external_recruiter_id <= 0) {
//                 return response()->json(data_res(422, 'Workassist mapping not found for the status changing user.', null), 422);
//             }

//             $workassistResponse = Http::connectTimeout(5)
//                 ->timeout(15)
//                 ->withHeaders([
//                     'authkey' => env('WORKASSIST_ATS_AUTH_KEY'),
//                     'Accept' => 'application/json',
//                 ])
//                 ->post(
//                     rtrim(env('WORKASSIST_API_URL'), '/') . '/api/v1/ats/job/approval-status-change',
//                     [
//                         'external_job_id' => $mapping->external_job_id,
//                         'action' => $statusActionMap[$statusId],
//                         'status_changed_by_id' => (int) $actorMapping->external_recruiter_id,
//                         ...($statusId === 28 ? ['remark' => 'Status changed to Rejected from ATS.'] : []),
//                     ]
//                 );

//             $workassistData = $workassistResponse->json();

//             if (
//                 ! $workassistResponse->successful()
//                 ||
//                 (int) ($workassistData['status'] ?? 0) !== 200
//             ) {
//                 return response()->json(
//                     data_res(
//                         422,
//                         'Unable to update job status on Workassist.',
//                         [
//                             'job_id' => $job->id,
//                             'external_job_id' => $mapping->external_job_id,
//                             'status_id' => $statusId,
//                             'workassist_response' => $workassistData,
//                         ]
//                     ),
//                     422
//                 );
//             }
//         }

//         $job->update([
//             'is_published' => (int) $job->is_published === 3 || (int) $job->status_id === 26 || (int) $request->status_id === 26 ? 3 : 2,
//             'status_id' => $request->status_id,
//             'admin_status_id' => $request->status_id,
//         ]);

//         if (
//             (int) $auditOldStatusId !==
//             (int) $job->status_id
//         ) {
//             AuditLogService::log(
//                 module: 'jobs',
//                 entityType: 'job',
//                 entityId: $job->id,
//                 action: 'status_updated',
//                 actor: $request->user(),
//                 data: [
//                     'job' => [
//                         'ats_job_id' =>
//                             $job->id,

//                         'workassist_job_id' =>
//                             $mapping?->external_job_id,

//                         'job_title' =>
//                             $job->job_title,

//                         'recruiter_id' =>
//                             $job->recruiter_id,
//                     ],

//                     'changed_fields' => [
//                         'status_id' => [
//                             'old' =>
//                                 $auditOldStatusId,

//                             'new' =>
//                                 $job->status_id,
//                         ],
//                     ],
//                 ],
//                 organizationId:
//                     $request->user()->organization_id
//                     ?? 1
//             );
//         }

//         return response()->json(data_res(200, 'Job status updated successfully', [
//             'job_id' => $job->id,
//             'status_id' => $job->status_id,
//         ]), 200);

//         });
//     } catch (Exception $e) {
//         Log::error('Job status change error: ' . $e->getMessage());

//         return response()->json(
//             data_res(
//                 500,
//                 Config::get('api_messages.went_wrong'),
//                 null
//             ),
//             500
//         );
//     }
// }

public function job_status_change(Request $request)
{
    try {
        return DB::transaction(function () use ($request) {
        $validator = Validator::make($request->all(), [
            'id' => 'required|exists:ats_job_basic_details,id',
            'status_id' => 'required|exists:ats_master_statuses,id',
        ]);

        if ($validator->fails()) {
            return response()->json(data_res(201, Config::get('api_messages.invalid'), $validator->errors()), 201);
        }

        $loginUser = $request->user();

        $job = JobBasicDetail::where('id', $request->id)
            ->when(! $loginUser->hasRole('super-admin'), function ($query) use ($loginUser) {
                $query->where('recruiter_id', $loginUser->id);
            })
            ->lockForUpdate()
            ->first();

        if (! $job) {
            return response()->json(data_res(404, 'Job not found', null), 404);
        }

        if (in_array((int) $request->status_id, [26, 28, 31], true)
            && app(\App\Services\Approvals\ApprovalQueryService::class)->hasActiveQueries(
                (int) (User::query()->whereKey($job->recruiter_id)->value('organization_id') ?? 1),
                'job', (int) $job->id
            )) {
            return response()->json(data_res(409, 'Approval process is restricted. Please close all active queries before approving or rejecting.', ['has_active_queries' => true]), 409);
        }

        $auditOldStatusId =
            $job->status_id;

        $mapping = AtsJobMapping::where('ats_job_id', $job->id)
            ->where('external_platform', 'workassist')
            ->whereNotNull('external_job_id')
            ->first();

        if ($mapping) {

            $statusActionMap = [
                24 => 'Draft',
                25 => 'Under Review',
                26 => 'Active',
                28 => 'Rejected',
                29 => 'Inactive',
                30 => 'Expired',
                31 => 'Approved',
                32 => 'Repost',
            ];

            $statusId = (int) $request->status_id;

            if (! isset($statusActionMap[$statusId])) {
                return response()->json(
                    data_res(
                        422,
                        'Selected status is not supported for Workassist status update.',
                        null
                    ),
                    422
                );
            }

            $actor = $request->user();
            $actorMapping = AtsUserRecruiterMapping::query()
                ->where('organization_id', $actor->organization_id ?? 1)
                ->where('ats_user_id', $actor->id)
                ->where('external_platform', 'workassist')
                ->where('is_active', true)
                ->whereNotNull('external_recruiter_id')
                ->first();

            if (! $actorMapping || (int) $actorMapping->external_recruiter_id <= 0) {
                return response()->json(data_res(422, 'Workassist mapping not found for the status changing user.', null), 422);
            }

            $workassistResponse = Http::connectTimeout(5)
                ->timeout(15)
                ->withHeaders([
                    'authkey' => env('WORKASSIST_ATS_AUTH_KEY'),
                    'Accept' => 'application/json',
                ])
                ->post(
                    rtrim(env('WORKASSIST_API_URL'), '/') . '/api/v1/ats/job/approval-status-change',
                    [
                        'external_job_id' => $mapping->external_job_id,
                        'action' => $statusActionMap[$statusId],
                        'status_changed_by_id' => (int) $actorMapping->external_recruiter_id,
                        ...($statusId === 28 ? ['remark' => 'Status changed to Rejected from ATS.'] : []),
                    ]
                );

            $workassistData = $workassistResponse->json();

            if (
                ! $workassistResponse->successful()
                ||
                (int) ($workassistData['status'] ?? 0) !== 200
            ) {
                return response()->json(
                    data_res(
                        422,
                        'Unable to update job status on Workassist.',
                        [
                            'job_id' => $job->id,
                            'external_job_id' => $mapping->external_job_id,
                            'status_id' => $statusId,
                            'workassist_response' => $workassistData,
                        ]
                    ),
                    422
                );
            }
        }

        $job->update([
            'is_published' => (int) $job->is_published === 3 || (int) $job->status_id === 26 || (int) $request->status_id === 26 ? 3 : 2,
            'status_id' => $request->status_id,
            'admin_status_id' => $request->status_id,
        ]);

        if (
            (int) $auditOldStatusId !==
            (int) $job->status_id
        ) {
            AuditLogService::log(
                module: 'jobs',
                entityType: 'job',
                entityId: $job->id,
                action: 'status_updated',
                actor: $request->user(),
                data: [
                    'job' => [
                        'ats_job_id' =>
                            $job->id,

                        'workassist_job_id' =>
                            $mapping?->external_job_id,

                        'job_title' =>
                            $job->job_title,

                        'recruiter_id' =>
                            $job->recruiter_id,
                    ],

                    'changed_fields' => [
                        'status_id' => [
                            'old' =>
                                $auditOldStatusId,

                            'new' =>
                                $job->status_id,
                        ],
                    ],
                ],
                organizationId:
                    $request->user()->organization_id
                    ?? 1
            );
        }

        return response()->json(data_res(200, 'Job status updated successfully', [
            'job_id' => $job->id,
            'status_id' => $job->status_id,
        ]), 200);

        });
    } catch (Exception $e) {
        Log::error('Job status change error: ' . $e->getMessage());

        return response()->json(
            data_res(
                500,
                Config::get('api_messages.went_wrong'),
                null
            ),
            500
        );
    }
}

    public function sync_workassist_job_status(Request $request)
{
    try {
        $user = $request->user();
        $visibleUserIds = $user->visibleUserIds();

        $mappings = AtsJobMapping::whereIn('published_by', $visibleUserIds)
            ->where('external_platform', 'workassist')
            ->whereNotNull('external_job_id')
            ->get();

        if ($request->filled('job_id')) {
            $mappings = $mappings->where('ats_job_id', $request->job_id);
        }

        if ($mappings->isEmpty()) {
            return response()->json(data_res(404, 'No mapped Workassist jobs found.', null), 404);
        }

        $externalJobIds = $mappings->pluck('external_job_id')->values()->toArray();

        $response = Http::withHeaders([
            'authkey' => env('WORKASSIST_ATS_AUTH_KEY', 'yPehu2u7yBe9eguuyAeAugeHaQynuRuyuvyp'),
            'Accept' => 'application/json',
        ])->post(rtrim(env('WORKASSIST_API_URL'), '/') . '/api/v1/ats/job-status-details', [
            'external_job_ids' => $externalJobIds,
        ]);

        if (! $response->successful()) {
            return response()->json(
                data_res(500, 'Unable to sync job status from Workassist.', null),
                500
            );
        }

        $responseJobs = collect(data_get($response->json(), 'data.jobs', []));

        foreach ($mappings as $mapping) {
            $workassistJob = $responseJobs
                ->firstWhere('external_job_id', $mapping->external_job_id);

            if (! $workassistJob) {
                continue;
            }

            JobBasicDetail::where('id', $mapping->ats_job_id)
                ->whereIn('recruiter_id', $visibleUserIds)
                ->update([
                    'status_id' => $workassistJob['status_id'],
                    'admin_status_id' => $workassistJob['admin_status_id'] ?? $workassistJob['status_id'],
                    'is_published' => $workassistJob['is_published'] ?? null,
                ]);
        }

        return response()->json(data_res(200, 'Job status synced successfully.', [
            'synced_count' => $responseJobs->count(),
        ]), 200);

    } catch (Exception $e) {
        Log::error('Sync Workassist job status error: ' . $e->getMessage());

        return response()->json(
            data_res(500, Config::get('api_messages.went_wrong'), null),
            500
        );
    }
}

public function job_detail(Request $request, $id)
{
    try {
        $job = JobBasicDetail::with([
            'jobLocation:id,country_id,state_id,city_name',
                'jobLocation.state:id,state_name',
            'preferredSkill:id,type,name,short_code',

            'workLevel:id,work_level_competency_id,job_basic_detail_id',
            'workLevel.workLevelCompetency:id,name',

            'coreCompetency:id,name,slug',
            'leadershipCompetency:id,name,slug',
            'roleSpecific:id,role_specific,job_basic_detail_id',

            'primaryResponsibilityDetail:id,job_basic_detail_id,does_reveal_company_name,display_company_name,primary_responsibilty,job_description,internship_type,internship_duration',

            'primaryResponsibilityDetail.preferredShift:id,type,name,short_code',
            'primaryResponsibilityDetail.jobType:id,type,name,short_code',
            'primaryResponsibilityDetail.WorkPlaceType:id,type,name,short_code',
            'primaryResponsibilityDetail.preferredGender:id,type,name,short_code',

            'primaryResponsibilityDetail.screeningQuestions:id,primary_responsibility_detail_id,master_question_id,question,is_mandate,type',
            'primaryResponsibilityDetail.screeningQuestions.options:id,job_screening_question_id,option',

            'status:id,name',
            'industry:id,name',
            'functionalArea:id,name',
            'workassistMapping:id,organization_id,ats_job_id,external_job_id,external_platform,published_by,external_recruiter_id,sync_status,sync_error,published_at',

            /*
            |--------------------------------------------------------------------------
            | Company Module
            |--------------------------------------------------------------------------
            */

            'companyDetail:id,job_basic_detail_id,company_id,primary_hr_contact_id,external_hr_contact_id,visibility_type',

            'companyDetail.company:id,company_code,company_name,legal_name,industry,status',

            'companyDetail.primaryHr:id,company_id,full_name,work_email,designation,status,is_primary',

            'companyDetail.externalHr:id,company_id,full_name,work_email,designation,status,is_primary',

            'visibilityUsers:id,first_name,last_name,email,mobile_country_code,mobile_number,status',

            'internalRecruiterResponsibilities:id,job_basic_detail_id,user_id,job_approval,sourcing,cv_approval',

            'internalRecruiterResponsibilities.user:id,first_name,last_name,email,mobile_country_code,mobile_number,status',
        ])
      ->where('id', $id)
->when(
    $request->user()->hasRole('super-admin'),
    function ($query) use ($request) {
        $visibleUserIds =
            method_exists(
                $request->user(),
                'visibleUserIds'
            )
                ? $request->user()->visibleUserIds()
                : [$request->user()->id];

        $query->whereIn(
            'recruiter_id',
            ! empty($visibleUserIds)
                ? $visibleUserIds
                : [-1]
        );
    }
)
->first();

        if (! $job) {
            return response()->json(
                data_res(404, 'Job not found', null),
                404
            );
        }

        $job->setAttribute('industry_name', $job->industry?->name ?? null);
        $job->setAttribute('functional_area_name', $job->functionalArea?->name ?? null);

        // Format only existing city_name values; preserve the jobLocation response structure.
        $job->jobLocation->each(function ($location) {
            $stateName = $location->state?->state_name;
            if ($stateName) {
                $location->city_name = $location->city_name . '-' . $stateName;
            }
            $location->unsetRelation('state');
        });

        /*
        |--------------------------------------------------------------------------
        | Company Module
        |--------------------------------------------------------------------------
        |
        | Same structure as job preview.
        |--------------------------------------------------------------------------
        */

        $companyDetail = $job->companyDetail;

        $job->setAttribute(
            'company_module',
            $companyDetail
                ? [
                    /*
                    |--------------------------------------------------------------------------
                    | Company
                    |--------------------------------------------------------------------------
                    */

                    'company' => $companyDetail->company
                        ? [
                            'id' =>
                                $companyDetail->company->id,

                            'company_code' =>
                                $companyDetail->company->company_code,

                            'name' =>
                                $companyDetail->company->company_name,

                            'legal_name' =>
                                $companyDetail->company->legal_name,

                            'industry' =>
                                $companyDetail->company->industry,

                            'status' =>
                                $companyDetail->company->status,
                        ]
                        : null,

                    /*
                    |--------------------------------------------------------------------------
                    | Primary Recruiter / Primary HR
                    |--------------------------------------------------------------------------
                    */

                    'primary_hr' => $companyDetail->primaryHr
                        ? [
                            'id' =>
                                $companyDetail->primaryHr->id,

                            'name' =>
                                $companyDetail->primaryHr->full_name,

                            'work_email' =>
                                $companyDetail->primaryHr->work_email,

                            'designation' =>
                                $companyDetail->primaryHr->designation,

                            'status' =>
                                $companyDetail->primaryHr->status,

                            'is_primary' =>
                                (bool)
                                $companyDetail->primaryHr->is_primary,
                        ]
                        : null,

                    /*
                    |--------------------------------------------------------------------------
                    | External Recruiter
                    |--------------------------------------------------------------------------
                    */

                    'external_hr' => $companyDetail->externalHr
                        ? [
                            'id' =>
                                $companyDetail->externalHr->id,

                            'name' =>
                                $companyDetail->externalHr->full_name,

                            'work_email' =>
                                $companyDetail->externalHr->work_email,

                            'designation' =>
                                $companyDetail->externalHr->designation,

                            'status' =>
                                $companyDetail->externalHr->status,

                            'is_primary' =>
                                (bool)
                                $companyDetail->externalHr->is_primary,
                        ]
                        : null,

                    /*
                    |--------------------------------------------------------------------------
                    | Visibility
                    |--------------------------------------------------------------------------
                    */

                    'visibility_type' =>
                        $companyDetail->visibility_type,

                    'visibility_user_ids' =>
                        $companyDetail->visibility_type === 'selected'
                            ? $job
                                ->visibilityUsers
                                ->pluck('id')
                                ->map(
                                    fn ($userId) =>
                                        (int) $userId
                                )
                                ->values()
                            : collect([]),

                    'visibility_users' =>
                        $companyDetail->visibility_type === 'selected'
                            ? $job
                                ->visibilityUsers
                                ->map(function ($visibilityUser) {
                                    return [
                                        'id' =>
                                            $visibilityUser->id,

                                        'name' =>
                                            trim(
                                                ($visibilityUser->first_name ?? '') .
                                                ' ' .
                                                ($visibilityUser->last_name ?? '')
                                            ),

                                        'email' =>
                                            $visibilityUser->email,

                                        'mobile_number' =>
                                            trim(
                                                ($visibilityUser->mobile_country_code ?? '') .
                                                ' ' .
                                                ($visibilityUser->mobile_number ?? '')
                                            ),

                                        'status' =>
                                            $visibilityUser->status,
                                    ];
                                })
                                ->values()
                            : collect([]),

                    /*
                    |--------------------------------------------------------------------------
                    | Internal Recruiter Responsibilities
                    |--------------------------------------------------------------------------
                    */

                    'internal_recruiter_responsibilities' =>
                        $job
                            ->internalRecruiterResponsibilities
                            ->map(function ($responsibility) {
                                return [
                                    'id' =>
                                        $responsibility->id,

                                    'user_id' =>
                                        $responsibility->user_id,

                                    'user' =>
                                        $responsibility->user
                                            ? [
                                                'id' =>
                                                    $responsibility->user->id,

                                                'name' =>
                                                    trim(
                                                        ($responsibility->user->first_name ?? '') .
                                                        ' ' .
                                                        ($responsibility->user->last_name ?? '')
                                                    ),

                                                'email' =>
                                                    $responsibility->user->email,

                                                'mobile_number' =>
                                                    trim(
                                                        ($responsibility->user->mobile_country_code ?? '') .
                                                        ' ' .
                                                        ($responsibility->user->mobile_number ?? '')
                                                    ),

                                                'status' =>
                                                    $responsibility->user->status,
                                            ]
                                            : null,

                                    'job_approval' =>
                                        (bool)
                                        $responsibility->job_approval,

                                    'sourcing' =>
                                        (bool)
                                        $responsibility->sourcing,

                                    'cv_approval' =>
                                        (bool)
                                        $responsibility->cv_approval,
                                ];
                            })
                            ->values(),
                ]
                : null
        );

        $job->setAttribute(
            'audit_log',
            $request->user()->hasRole('super-admin')
                ? AuditLogService::getEntityLog(
                    organizationId:
                        $request->user()->organization_id
                        ?? 1,

                    module:
                        'jobs',

                    entityType:
                        'job',

                    entityId:
                        $job->id
                )
                : null
        );

        return response()->json(
            data_res(200, 'Job details fetched successfully.', $job),
            200
        );

    } catch (Exception $e) {
        Log::error('Job detail error: ' . $e->getMessage());

        return response()->json(
            data_res(500, Config::get('api_messages.went_wrong'), null),
            500
        );
    }
}



public function alignJobPipeline(Request $request, $job_id)
{
    DB::beginTransaction();

    try {
        $user = $request->user();
        $organizationId = $user->organization_id ?? 1;

        $visibleUserIds = method_exists($user, 'visibleUserIds')
            ? $user->visibleUserIds()
            : [$user->id];

        /*
        |--------------------------------------------------------------------------
        | Super Admin
        |--------------------------------------------------------------------------
        */

        $isSuperAdmin =
            (int) $user->id === 1
            ||
            $user->hasRole('super-admin');

        $validator = Validator::make($request->all(), [
            'job_source' => 'required|in:workassist_job,ats_posted_workassist_job,ats_jobs_only',
            'pipeline_id' => 'required|exists:ats_pipelines,id',
        ]);

        if ($validator->fails()) {
            DB::rollBack();

            return response()->json(
                data_res(
                    201,
                    Config::get('api_messages.invalid'),
                    $validator->errors()
                ),
                201
            );
        }

        $pipeline = Pipeline::where('id', $request->pipeline_id)
            ->where('organization_id', $organizationId)
            ->where('status', 'active')
            ->first();

        if (! $pipeline) {
            DB::rollBack();

            return response()->json(
                data_res(
                    404,
                    'Active pipeline not found.',
                    [
                        'pipeline_id' => $request->pipeline_id,
                    ]
                ),
                404
            );
        }

        /*
        |--------------------------------------------------------------------------
        | ATS Jobs
        |--------------------------------------------------------------------------
        */

        if (
            in_array(
                $request->job_source,
                [
                    'ats_posted_workassist_job',
                    'ats_jobs_only',
                ],
                true
            )
        ) {
            /*
            |--------------------------------------------------------------------------
            | Get ATS Job
            |--------------------------------------------------------------------------
            |
            | Do not restrict by visibleUserIds here because sourcing permission
            | may belong to a user who did not create the job.
            |--------------------------------------------------------------------------
            */

            $job = JobBasicDetail::where(
                'id',
                $job_id
            )->first();

            if (! $job) {
                DB::rollBack();

                return response()->json(
                    data_res(
                        404,
                        'ATS job not found.',
                        [
                            'job_id' => $job_id,
                        ]
                    ),
                    404
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Job Creator Check
            |--------------------------------------------------------------------------
            */

            $isJobCreator =
                (int) $job->recruiter_id ===
                (int) $user->id;

            /*
            |--------------------------------------------------------------------------
            | Sourcing Permission Check
            |--------------------------------------------------------------------------
            */

            $hasSourcingPermission =
                AtsJobInternalRecruiterResponsibility::query()
                    ->where(
                        'job_basic_detail_id',
                        $job->id
                    )
                    ->where(
                        'user_id',
                        $user->id
                    )
                    ->where(
                        'sourcing',
                        true
                    )
                    ->exists();

            /*
            |--------------------------------------------------------------------------
            | Permission
            |--------------------------------------------------------------------------
            |
            | Allowed:
            |
            | Super Admin
            | OR
            | Job Creator
            | OR
            | Internal Recruiter having sourcing permission for this job.
            |--------------------------------------------------------------------------
            */

            if (
                ! $isSuperAdmin
                &&
                ! $isJobCreator
                &&
                ! $hasSourcingPermission
            ) {
                DB::rollBack();

                return response()->json(
                    data_res(
                        403,
                        'You are not authorized to align this job with a pipeline. Only the job creator or an internal recruiter with sourcing permission can perform this action.',
                        [
                            'job_id' =>
                                $job->id,

                            'job_title' =>
                                $job->job_title,

                            'is_job_creator' =>
                                false,

                            'has_sourcing_permission' =>
                                false,

                            'is_super_admin' =>
                                false,
                        ]
                    ),
                    403
                );
            }

            /*
            |--------------------------------------------------------------------------
            | EXISTING LOGIC - UNCHANGED
            |--------------------------------------------------------------------------
            */

            $job->update([
                'pipeline_id' => $pipeline->id,
            ]);

            $mapping = JobPipelineMapping::updateOrCreate(
                [
                    'job_source' =>
                        $request->job_source,

                    'job_id' =>
                        $job->id,
                ],
                [
                    'organization_id' =>
                        $organizationId,

                    'created_by' =>
                        $user->id,

                    'external_job_id' =>
                        null,

                    'pipeline_id' =>
                        $pipeline->id,

                    'status' =>
                        'active',
                ]
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Workassist Job
        |--------------------------------------------------------------------------
        |
        | Existing logic completely unchanged.
        |--------------------------------------------------------------------------
        */

        if (
            $request->job_source ===
            'workassist_job'
        ) {
            $externalRecruiterIds =
                AtsUserRecruiterMapping::whereIn(
                    'ats_user_id',
                    $visibleUserIds
                )
                    ->where(
                        'external_platform',
                        'workassist'
                    )
                    ->where(
                        'is_active',
                        true
                    )
                    ->whereNotNull(
                        'external_recruiter_id'
                    )
                    ->pluck(
                        'external_recruiter_id'
                    )
                    ->filter()
                    ->map(
                        fn ($id) =>
                            (int) $id
                    )
                    ->unique()
                    ->values()
                    ->toArray();

            if (
                empty(
                    $externalRecruiterIds
                )
            ) {
                DB::rollBack();

                return response()->json(
                    data_res(
                        403,
                        'Workassist recruiter mapping not found for this ATS user.',
                        null
                    ),
                    403
                );
            }

            $checkResponse =
                Http::withHeaders([
                    'authkey' =>
                        env(
                            'WORKASSIST_ATS_AUTH_KEY',
                            'yPehu2u7yBe9eguuyAeAugeHaQynuRuyuvyp'
                        ),

                    'Accept' =>
                        'application/json',
                ])
                    ->post(
                        rtrim(env('WORKASSIST_API_URL'), '/') . '/api/v1/ats/check-job-access',
                        [
                            'external_job_id' =>
                                $job_id,

                            'external_recruiter_ids' =>
                                $externalRecruiterIds,
                        ]
                    );

            if (
                ! $checkResponse->successful()
            ) {
                DB::rollBack();

                return response()->json(
                    data_res(
                        500,
                        'Unable to verify Workassist job access.',
                        [
                            'workassist_response' =>
                                $checkResponse->json(),
                        ]
                    ),
                    500
                );
            }

            $checkData =
                $checkResponse->json();

            if (
                ($checkData['status'] ?? null)
                != 200
            ) {
                DB::rollBack();

                return response()->json(
                    data_res(
                        $checkData['status'] ?? 403,
                        $checkData['message']
                            ?? 'You are not authorized to manage this Workassist job.',
                        $checkData['data'] ?? null
                    ),
                    $checkData['status'] ?? 403
                );
            }

            /*
            |--------------------------------------------------------------------------
            | EXISTING LOGIC - UNCHANGED
            |--------------------------------------------------------------------------
            */

            $mapping =
                JobPipelineMapping::updateOrCreate(
                    [
                        'job_source' =>
                            'workassist_job',

                        'external_job_id' =>
                            $job_id,
                    ],
                    [
                        'organization_id' =>
                            $organizationId,

                        'created_by' =>
                            $user->id,

                        'job_id' =>
                            null,

                        'pipeline_id' =>
                            $pipeline->id,

                        'status' =>
                            'active',
                    ]
                );
        }

        DB::commit();

        return response()->json(
            data_res(
                200,
                'Pipeline aligned to job successfully.',
                $mapping
                    ->fresh()
                    ->load('pipeline')
            ),
            200
        );

    } catch (Exception $e) {
        DB::rollBack();

        Log::error(
            'Pipeline job align error: ' .
            $e->getMessage(),
            [
                'line' =>
                    $e->getLine(),

                'file' =>
                    $e->getFile(),
            ]
        );

        return response()->json(
            data_res(
                500,
                Config::get(
                    'api_messages.went_wrong'
                ),
                [
                    'error' =>
                        $e->getMessage(),

                    'line' =>
                        $e->getLine(),
                ]
            ),
            500
        );
    }
}
    
    
  

private function buildJobAuditSnapshot(JobBasicDetail $job): array
{
    $job = JobBasicDetail::with([
        'jobLocation:id,country_id,state_id,city_name',
        'preferredSkill:id,type,name,short_code',
        'workLevel:id,work_level_competency_id,job_basic_detail_id',
        'coreCompetency:id,name,slug',
        'leadershipCompetency:id,name,slug',
        'roleSpecific:id,role_specific,job_basic_detail_id',
        'primaryResponsibilityDetail:id,job_basic_detail_id,does_reveal_company_name,display_company_name,primary_responsibilty,job_description,internship_type,internship_duration',
        'primaryResponsibilityDetail.preferredShift:id,type,name,short_code',
        'primaryResponsibilityDetail.jobType:id,type,name,short_code',
        'primaryResponsibilityDetail.WorkPlaceType:id,type,name,short_code',
        'primaryResponsibilityDetail.preferredGender:id,type,name,short_code',
        'primaryResponsibilityDetail.screeningQuestions:id,primary_responsibility_detail_id,master_question_id,question,is_mandate,type',
        'primaryResponsibilityDetail.screeningQuestions.options:id,job_screening_question_id,option',
        'companyDetail:id,job_basic_detail_id,company_id,primary_hr_contact_id,external_hr_contact_id,visibility_type',
        'visibilityUsers:id',
        'internalRecruiterResponsibilities:id,job_basic_detail_id,user_id,job_approval,sourcing,cv_approval',
        'workassistMapping:id,organization_id,ats_job_id,external_job_id,external_platform,published_by,external_recruiter_id,sync_status,sync_error,published_at',
    ])->find($job->id);

    if (! $job) {
        return [];
    }

    $primary =
        $job->primaryResponsibilityDetail;

    $pipelineMapping =
        JobPipelineMapping::query()
            ->where(
                'job_id',
                $job->id
            )
            ->whereIn(
                'job_source',
                [
                    'ats_jobs_only',
                    'ats_posted_workassist_job',
                ]
            )
            ->where(
                'status',
                'active'
            )
            ->first();

    return [
        'id' =>
            (int) $job->id,

        'recruiter_id' =>
            $job->recruiter_id !== null
                ? (int) $job->recruiter_id
                : null,

        'job_title' =>
            $job->job_title,

        'industry_id' =>
            $job->industry_id,

        'specialization_id' =>
            $job->specialization_id,

        'industry_other' =>
            $job->industry_other,

        'functional_area_id' =>
            $job->functional_area_id,

        'functional_area_other' =>
            $job->functional_area_other,

        'min_experience_id' =>
            $job->min_experience_id,

        'max_experience_id' =>
            $job->max_experience_id,

        'ctc_type' =>
            $job->ctc_type,

        'fixed_ctc' =>
            $job->fixed_ctc,

        'min_ctc' =>
            $job->min_ctc,

        'max_ctc' =>
            $job->max_ctc,

        'educational_qualification_id' =>
            $job->educational_qualification_id,

        'qualification_other' =>
            $job->qualification_other,

        'num_open_position' =>
            $job->num_open_position,

        'skills_other' =>
            $job->skills_other,

        'publish_language' =>
            $job->publish_language,

        'status_id' =>
            $job->status_id,

        'admin_status_id' =>
            $job->admin_status_id,

        'is_published' =>
            $job->is_published,

        'job_post_date' =>
            $job->job_post_date,

        'job_location_ids' =>
            $job->jobLocation
                ->pluck('id')
                ->map(fn ($value) => (int) $value)
                ->sort()
                ->values()
                ->all(),

        'preferred_skill_ids' =>
            $job->preferredSkill
                ->pluck('id')
                ->map(fn ($value) => (int) $value)
                ->sort()
                ->values()
                ->all(),

        'work_level_competency_id' =>
            $job->workLevel?->work_level_competency_id,

        'core_competency_ids' =>
            $job->coreCompetency
                ->pluck('id')
                ->map(fn ($value) => (int) $value)
                ->sort()
                ->values()
                ->all(),

        'leadership_competency_ids' =>
            $job->leadershipCompetency
                ->pluck('id')
                ->map(fn ($value) => (int) $value)
                ->sort()
                ->values()
                ->all(),

        'role_specific' =>
            $job->roleSpecific
                ->pluck('role_specific')
                ->filter(fn ($value) => $value !== null)
                ->values()
                ->all(),

        'primary_responsibility' =>
            $primary
                ? [
                    'does_reveal_company_name' =>
                        $primary->does_reveal_company_name,

                    'display_company_name' =>
                        $primary->display_company_name,

                    'primary_responsibilty' =>
                        $primary->primary_responsibilty,

                    'job_description' =>
                        $primary->job_description,

                    'internship_type' =>
                        $primary->internship_type,

                    'internship_duration' =>
                        $primary->internship_duration,

                    'preferred_shift_ids' =>
                        $primary->preferredShift
                            ->pluck('id')
                            ->map(fn ($value) => (int) $value)
                            ->sort()
                            ->values()
                            ->all(),

                    'job_type_ids' =>
                        $primary->jobType
                            ->pluck('id')
                            ->map(fn ($value) => (int) $value)
                            ->sort()
                            ->values()
                            ->all(),

                    'work_place_ids' =>
                        $primary->WorkPlaceType
                            ->pluck('id')
                            ->map(fn ($value) => (int) $value)
                            ->sort()
                            ->values()
                            ->all(),

                    'preferred_gender_ids' =>
                        $primary->preferredGender
                            ->pluck('id')
                            ->map(fn ($value) => (int) $value)
                            ->sort()
                            ->values()
                            ->all(),

                    'questionnaire' =>
                        $primary->screeningQuestions
                            ->map(function ($question) {
                                return [
                                    'id' =>
                                        (int) $question->id,

                                    'master_question_id' =>
                                        $question->master_question_id,

                                    'question' =>
                                        $question->question,

                                    'is_mandate' =>
                                        (bool) $question->is_mandate,

                                    'type' =>
                                        $question->type,

                                    'options' =>
                                        $question->options
                                            ->pluck('option')
                                            ->values()
                                            ->all(),
                                ];
                            })
                            ->values()
                            ->all(),
                ]
                : null,

        'company_module' =>
            $job->companyDetail
                ? [
                    'company_id' =>
                        $job->companyDetail->company_id,

                    'primary_hr_contact_id' =>
                        $job->companyDetail->primary_hr_contact_id,

                    'external_hr_contact_id' =>
                        $job->companyDetail->external_hr_contact_id,

                    'visibility_type' =>
                        $job->companyDetail->visibility_type,

                    'visibility_user_ids' =>
                        $job->visibilityUsers
                            ->pluck('id')
                            ->map(fn ($value) => (int) $value)
                            ->sort()
                            ->values()
                            ->all(),

                    'internal_recruiter_responsibilities' =>
                        $job->internalRecruiterResponsibilities
                            ->map(function ($responsibility) {
                                return [
                                    'user_id' =>
                                        (int) $responsibility->user_id,

                                    'job_approval' =>
                                        (bool) $responsibility->job_approval,

                                    'sourcing' =>
                                        (bool) $responsibility->sourcing,

                                    'cv_approval' =>
                                        (bool) $responsibility->cv_approval,
                                ];
                            })
                            ->sortBy('user_id')
                            ->values()
                            ->all(),
                ]
                : null,

        'pipeline' =>
            $pipelineMapping
                ? [
                    'mapping_id' =>
                        (int) $pipelineMapping->id,

                    'pipeline_id' =>
                        (int) $pipelineMapping->pipeline_id,

                    'job_source' =>
                        $pipelineMapping->job_source,

                    'external_job_id' =>
                        $pipelineMapping->external_job_id,

                    'status' =>
                        $pipelineMapping->status,
                ]
                : null,

        'workassist_mapping' =>
            $job->workassistMapping
                ? [
                    'external_job_id' =>
                        $job->workassistMapping->external_job_id,

                    'external_platform' =>
                        $job->workassistMapping->external_platform,

                    'published_by' =>
                        $job->workassistMapping->published_by,

                    'external_recruiter_id' =>
                        $job->workassistMapping->external_recruiter_id,

                    'sync_status' =>
                        $job->workassistMapping->sync_status,
                ]
                : null,
    ];
}

private function buildAuditChangedFields(
    array $before,
    array $after
): array {
    $changedFields = [];

    $keys = array_unique(
        array_merge(
            array_keys($before),
            array_keys($after)
        )
    );

    foreach ($keys as $key) {
        $oldValue =
            $before[$key]
            ?? null;

        $newValue =
            $after[$key]
            ?? null;

        if ($oldValue !== $newValue) {
            $changedFields[$key] = [
                'old' => $oldValue,
                'new' => $newValue,
            ];
        }
    }

    return $changedFields;
}

}