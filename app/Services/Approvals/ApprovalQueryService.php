<?php
namespace App\Services\Approvals;

use App\Models\AtsCommon\AtsApprovalQuery;
use App\Models\AtsCommon\AtsJobMapping;
use App\Models\Approval\AtsCandidateCvApproval;
use App\Models\Job\JobBasicDetail;
use App\Models\Job\AtsJobInternalRecruiterResponsibility;
use App\Models\User;
use App\Services\AtsNotificationService;
use App\Services\AuditLogService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ApprovalQueryService
{
    public function isAdmin(User $user): bool
    {
        return (int) $user->id === 1 || $user->hasRole('super-admin');
    }

    public function scope(User $user)
    {
        return AtsApprovalQuery::query()->when(!$this->isAdmin($user), function ($q) use ($user) {
            $q->where('organization_id', $user->organization_id ?? 1)
                ->where(function ($q) use ($user) {
                    $q->where('requested_by', $user->id)->orWhere('raised_by', $user->id)
                        ->orWhereJsonContains('tagged_user_ids', (int) $user->id)
                        ->orWhereHas('job', fn ($job) => $job->where('recruiter_id', $user->id))
                        ->orWhere(function ($q) use ($user) {
                            foreach (['job' => 'job_approval', 'cv' => 'cv_approval'] as $type => $column) {
                                $q->orWhere(function ($q) use ($user, $type, $column) {
                                    $q->where('approval_type', $type)->whereIn('job_id',
                                        AtsJobInternalRecruiterResponsibility::query()
                                            ->where('user_id', $user->id)->where($column, true)
                                            ->select('job_basic_detail_id'));
                                });
                            }
                        });
                });
        });
    }

    public function participants(int $jobId, string $type, int $org): array
    {
        $ids = AtsJobInternalRecruiterResponsibility::query()
            ->where('job_basic_detail_id', $jobId)
            ->where($type === 'job' ? 'job_approval' : 'cv_approval', true)->pluck('user_id');
        return User::query()->where('organization_id', $org)->whereIn('id', $ids)
            ->pluck('id')->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    private function formatIndiaDateTime($value): ?string
{
    if (! $value) {
        return null;
    }

    return \Carbon\Carbon::parse($value, 'UTC')
        ->setTimezone('Asia/Kolkata')
        ->format('Y-m-d H:i:s');
}

    // public function raise(User $user, array $data): AtsApprovalQuery
    // {
    //     return DB::transaction(function () use ($user, $data) {
    //         $type = $data['approval_type'];
    //         $cv = null;
    //         if ($type === 'cv') {
    //             $candidateSource = $data['candidate_source'];
    //             $candidateId = (int) $data['candidate_id'];
    //             $jobId = (int) $data['job_id'];
    //             abort_unless(in_array($candidateSource, ['ats_candidate', 'workassist_candidate'], true), 422, 'Invalid candidate source.');
    //             $cv = AtsCandidateCvApproval::query()
    //                 ->where('job_id', $jobId)
    //                 ->where('candidate_source', $candidateSource)
    //                 ->where($candidateSource === 'ats_candidate' ? 'candidate_id' : 'external_candidate_id', $candidateId)
    //                 ->where('status', 'Pending')
    //                 ->whereIn('job_source', ['ats_jobs_only', 'ats_posted_workassist_job'])
    //                 ->when(! $this->isAdmin($user), fn ($query) => $query->where('organization_id', $user->organization_id ?? 1))
    //                 ->latest('updated_at')->latest('id')->lockForUpdate()->first();
    //             abort_unless($cv, 404, 'Pending CV approval not found for this candidate and job.');
    //         }
    //         $job = JobBasicDetail::query()->whereKey($cv ? $cv->job_id : $data['job_id'])
    //             ->lockForUpdate()->firstOrFail();
    //         $owner = User::query()->findOrFail($job->recruiter_id);
    //         $org = (int) ($cv ? $cv->organization_id : ($owner->organization_id ?? 1));
    //         $requester = (int) ($cv ? $cv->requested_by : $job->recruiter_id);
    //         $tagged = $this->participants($job->id, $type, $org);
    //         abort_unless($this->isAdmin($user) || ((int) ($user->organization_id ?? 1) === $org
    //             && in_array((int) $user->id, $tagged, true)
    //             && (int) $user->id !== $requester && (int) $user->id !== (int) $job->recruiter_id), 403, 'Not authorized to raise this query.');
    //         if ($cv) {
    //             abort_unless(in_array($cv->job_source, ['ats_jobs_only','ats_posted_workassist_job'], true), 422, 'Unsupported job source.');
    //             abort_unless($cv->status === 'Pending', 422, 'CV approval is not pending.');
    //         } else {
    //             abort_unless((int) $job->status_id === 25, 422, 'Job is not under review.');
    //         }
    //         $hasActiveQuery = AtsApprovalQuery::query()
    //             ->where('organization_id', $org)
    //             ->where('job_id', $job->id)
    //             ->whereIn('status', ['Open', 'In Progress'])
    //             ->lockForUpdate()->first(['id']);
    //         abort_if($hasActiveQuery, 409, 'An active query already exists on this job. Please close it before raising a new query.');
    //         $mapping = AtsJobMapping::query()->where('ats_job_id', $job->id)
    //             ->where('organization_id', $org)->where('external_platform', 'workassist')
    //             ->where('sync_status', 'published')->whereNotNull('external_job_id')->first();
    //         $query = AtsApprovalQuery::create([
    //             'organization_id' => $org, 'query_number' => 'AQ-'.Str::uuid(),
    //             'approval_type' => $type, 'approval_id' => $cv?->id,
    //             'job_id' => $job->id, 'job_source' => $cv ? $cv->job_source : ($mapping ? 'ats_posted_workassist_job' : 'ats_jobs_only'),
    //             'external_job_id' => $cv ? $cv->external_job_id : $mapping?->external_job_id,
    //             'candidate_source' => $cv?->candidate_source, 'candidate_id' => $cv?->candidate_id,
    //             'external_candidate_id' => $cv?->external_candidate_id,
    //             'requested_by' => $requester, 'raised_by' => $user->id, 'tagged_user_ids' => $tagged,
    //             'subject' => $data['subject'], 'note' => $data['note'], 'status' => 'Open',
    //             'conversation' => [$this->event($user, 'raised', $data['note'])],
    //         ]);
    //         $this->activity($query, $user, 'raised');
    //         return $query;
    //     });
    // }
    public function raise(User $user, array $data): AtsApprovalQuery
{
    return DB::transaction(function () use ($user, $data) {
        $type = $data['approval_type'];
        $cv = null;

        if ($type === 'cv') {
            $candidateSource = $data['candidate_source'];
            $candidateId = (int) $data['candidate_id'];
            $jobId = (int) $data['job_id'];

            abort_unless(in_array($candidateSource, ['ats_candidate', 'workassist_candidate'], true), 422, 'Invalid candidate source.');

            $cv = AtsCandidateCvApproval::query()
                ->where('job_id', $jobId)
                ->where('candidate_source', $candidateSource)
                ->where($candidateSource === 'ats_candidate' ? 'candidate_id' : 'external_candidate_id', $candidateId)
                ->where('status', 'Pending')
                ->whereIn('job_source', ['ats_jobs_only', 'ats_posted_workassist_job'])
                ->when(! $this->isAdmin($user), fn ($query) => $query->where('organization_id', $user->organization_id ?? 1))
                ->latest('updated_at')->latest('id')->lockForUpdate()->first();

            abort_unless($cv, 404, 'Pending CV approval not found for this candidate and job.');
        }

        $job = JobBasicDetail::query()->whereKey($cv ? $cv->job_id : $data['job_id'])
            ->lockForUpdate()->firstOrFail();

        $owner = User::query()->findOrFail($job->recruiter_id);

        $org = (int) ($cv ? $cv->organization_id : ($owner->organization_id ?? 1));

        $requester = (int) ($cv ? $cv->requested_by : $job->recruiter_id);

        $tagged = $this->participants($job->id, $type, $org);

        abort_unless($this->isAdmin($user) || ((int) ($user->organization_id ?? 1) === $org
            && in_array((int) $user->id, $tagged, true)
            && (int) $user->id !== $requester && (int) $user->id !== (int) $job->recruiter_id), 403, 'Not authorized to raise this query.');

        if ($cv) {
            abort_unless(in_array($cv->job_source, ['ats_jobs_only','ats_posted_workassist_job'], true), 422, 'Unsupported job source.');
            abort_unless($cv->status === 'Pending', 422, 'CV approval is not pending.');
        } else {
            abort_unless((int) $job->status_id === 25, 422, 'Job is not under review.');
        }

        // Check active query for the same approval context only.
        $hasActiveQuery = AtsApprovalQuery::query()
            ->where('organization_id', $org)
            ->where('job_id', $job->id)
            ->where('approval_type', $type)
            ->when($type === 'cv', fn ($query) => $query->where('approval_id', $cv->id))
            ->whereIn('status', ['Open', 'In Progress'])
            ->lockForUpdate()->first(['id']);

        abort_if($hasActiveQuery, 409, 'An active query already exists on this job. Please close it before raising a new query.');

        $mapping = AtsJobMapping::query()->where('ats_job_id', $job->id)
            ->where('organization_id', $org)->where('external_platform', 'workassist')
            ->where('sync_status', 'published')->whereNotNull('external_job_id')->first();

        $query = AtsApprovalQuery::create([
            'organization_id' => $org, 'query_number' => 'AQ-'.Str::uuid(),
            'approval_type' => $type, 'approval_id' => $cv?->id,
            'job_id' => $job->id, 'job_source' => $cv ? $cv->job_source : ($mapping ? 'ats_posted_workassist_job' : 'ats_jobs_only'),
            'external_job_id' => $cv ? $cv->external_job_id : $mapping?->external_job_id,
            'candidate_source' => $cv?->candidate_source, 'candidate_id' => $cv?->candidate_id,
            'external_candidate_id' => $cv?->external_candidate_id,
            'requested_by' => $requester, 'raised_by' => $user->id, 'tagged_user_ids' => $tagged,
            'subject' => $data['subject'], 'note' => $data['note'], 'status' => 'Open',
            'conversation' => [$this->event($user, 'raised', $data['note'])],
        ]);

        $this->activity($query, $user, 'raised');

        return $query;
    });
}

    private function event(User $user, string $action, ?string $message): array
    {
        return ['event_id' => (string) Str::uuid(), 'action' => $action, 'user_id' => $user->id,
            'name' => $user->full_name, 'message' => $message, 'datetime' => now()->toDateTimeString()];
    }

    public function change(User $user, int $id, string $action, ?string $message): AtsApprovalQuery
    {
        return DB::transaction(function () use ($user, $id, $action, $message) {
            $query = $this->scope($user)->whereKey($id)->lockForUpdate()->firstOrFail();
            abort_unless(in_array($action, ['replied','closed'], true), 422);
            abort_if($query->status === 'Closed', 409, 'Query is already closed.');
            $admin = $this->isAdmin($user);
            $raiser = (int) $query->raised_by === (int) $user->id;
            $requester = (int) $query->requested_by === (int) $user->id;
            $tagged = in_array((int) $user->id, $this->participants($query->job_id, $query->approval_type, $query->organization_id), true);
            abort_unless($action === 'closed' ? ($admin || $raiser) : $this->canReplyToQuery($user, $query), 403);
            $history = $query->conversation ?? [];
            $history[] = $this->event($user, $action, $message);
            $query->conversation = $history;
            if ($action === 'closed') {
                $query->status = 'Closed'; $query->closed_by = $user->id;
                $query->closed_at = now(); $query->closing_note = $message;
            } else {
                $query->status = 'In Progress'; $query->last_replied_by = $user->id;
                $query->last_replied_at = now();
            }
            $query->save();
            $this->activity($query, $user, $action);
            return $query;
        });
    }

    public function queryDetails(
    User $user,
    AtsApprovalQuery $query
): array {
    $query = $this->withActionFlags($user, $query);

    $query->loadMissing([
        'job.companyDetail.company',
        'job.jobLocation.state',
    ]);

    $job = $query->job;

    /*
    |--------------------------------------------------------------------------
    | Conversation Users
    |--------------------------------------------------------------------------
    */

    $conversation = collect($query->conversation ?? []);

    $userIds = $conversation
        ->pluck('user_id')
        ->merge([
            $query->raised_by,
            $query->requested_by,
        ])
        ->filter()
        ->unique()
        ->values();

    $users = User::query()
        ->whereIn('id', $userIds)
        ->get([
            'id',
            'first_name',
            'last_name',
            'avatar',
        ])
        ->keyBy('id');

    $person = function ($userId, $fallbackName = null) use ($users) {
        $person = $users->get($userId);

        return [
            'id' => $userId ? (int) $userId : null,
            'name' => $person?->full_name ?? $fallbackName,
            'profile_image' => $person?->avatar_url,
        ];
    };

    /*
    |--------------------------------------------------------------------------
    | Job Details
    |--------------------------------------------------------------------------
    */

    $jobDetails = [
        'job_id' => $query->job_id,
        'job_source' => $query->job_source,
        'job_title' => $job?->job_title,
        'company_name' => $job?->companyDetail?->company?->company_name,

        'job_location' => $job
            ? $job->jobLocation
                ->map(function ($location) {
                    $state = $location->state?->state_name;

                    return $state
                        ? $location->city_name . '-' . $state
                        : $location->city_name;
                })
                ->filter()
                ->unique()
                ->values()
                ->all()
            : [],
    ];

    /*
    |--------------------------------------------------------------------------
    | Basic Query Details
    |--------------------------------------------------------------------------
    */

    $data = [
        'id' => $query->id,
        'query_number' => $query->query_number,
        'approval_type' => $query->approval_type,
    ];

    /*
    |--------------------------------------------------------------------------
    | CV Approval Candidate Details
    |--------------------------------------------------------------------------
    */

    if ($query->approval_type === AtsApprovalQuery::TYPE_CV) {
        $data['approval_id'] = $query->approval_id;

        $data['candidate_details'] =
            $this->queryCandidateDetails($query);
    }

    $data['job_details'] = $jobDetails;

    $data['subject'] = $query->subject;

    $data['status'] = $query->status;

    $data['raised_by'] = $person(
        $query->raised_by,
        $conversation->firstWhere('action', 'raised')['name'] ?? null
    );

    $data['requested_by'] = $person(
        $query->requested_by
    );

    /*
    |--------------------------------------------------------------------------
    | Query Conversation
    |--------------------------------------------------------------------------
    */

    $data['conversation'] = $conversation
        ->map(function ($event) use ($person) {
            return [
                'action' => $event['action'] ?? null,

                'user' => $person(
                    $event['user_id'] ?? null,
                    $event['name'] ?? null
                ),

                'message' => $event['message'] ?? null,

               'datetime' => $this->formatIndiaDateTime(
    $event['datetime'] ?? null
),
            ];
        })
        ->values()
        ->all();

    /*
    |--------------------------------------------------------------------------
    | Existing Action Permissions
    |--------------------------------------------------------------------------
    */

    $data['is_active'] = (bool) $query->is_active;

    $data['can_reply'] = (bool) $query->can_reply;

    $data['can_close'] = (bool) $query->can_close;

    return $data;
}

private function queryCandidateDetails(
    AtsApprovalQuery $query
): array {
    $data = [
        'candidate_id' => $query->candidate_id,
        'external_candidate_id' => $query->external_candidate_id,
        'candidate_source' => $query->candidate_source,
        'name' => null,
        'profile_image' => null,
    ];

    /*
    |--------------------------------------------------------------------------
    | ATS Candidate
    |--------------------------------------------------------------------------
    */

    if ($query->candidate_source === 'ats_candidate') {
        $query->loadMissing('candidate');

        $candidate = $query->candidate;

        $data['name'] = $candidate?->full_name;

        return $data;
    }

    /*
    |--------------------------------------------------------------------------
    | Workassist Candidate
    |--------------------------------------------------------------------------
    */

    if (! $query->external_candidate_id) {
        return $data;
    }

    try {
        $externalCandidateId =
            (int) $query->external_candidate_id;

        $url = rtrim(
            (string) env('WORKASSIST_API_URL'),
            '/'
        ) . '/api/v1/ats/job-seekers-details';

        if (! filter_var($url, FILTER_VALIDATE_URL)) {
            return $data;
        }

        $response = \Illuminate\Support\Facades\Http::connectTimeout(5)
            ->timeout(15)
            ->withHeaders([
                'authkey' => env('WORKASSIST_ATS_AUTH_KEY'),
                'Accept' => 'application/json',
            ])
            ->post($url, [
                'job_seeker_ids' => [
                    $externalCandidateId,
                ],
            ]);

        if (
            ! $response->successful()
            || (int) data_get($response->json(), 'status') !== 200
        ) {
            return $data;
        }

        $items = data_get(
            $response->json(),
            'data',
            []
        );

        if (isset($items['job_seekers'])) {
            $items = data_get(
                $items,
                'job_seekers.data',
                data_get($items, 'job_seekers', [])
            );
        }

        if (
            isset($items['data'])
            && is_array($items['data'])
        ) {
            $items = $items['data'];
        }

        if (! is_array($items)) {
            return $data;
        }

        $candidate = collect($items)
            ->first(function ($item) use ($externalCandidateId) {
                return is_array($item)
                    && (int) data_get($item, 'id') === $externalCandidateId;
            });

        if ($candidate) {
            $data['name'] =
                data_get($candidate, 'full_name')
                ?: data_get($candidate, 'name')
                ?: trim(
                    data_get($candidate, 'first_name', '')
                    . ' '
                    . data_get($candidate, 'last_name', '')
                )
                ?: null;

            $data['profile_image'] = data_get(
                $candidate,
                'profile_image'
            );
        }
    } catch (\Throwable $exception) {
        \Illuminate\Support\Facades\Log::warning(
            'Approval query candidate details fetch failed.',
            [
                'query_id' => $query->id,
                'external_candidate_id' => $query->external_candidate_id,
                'message' => $exception->getMessage(),
            ]
        );
    }

    return $data;
}

// START: APPROVAL QUERY SECTION

public function listQueryFlags(
    User $user,
    string $type,
    array $ids
): array {
    if (! in_array($type, ['job', 'cv'], true)) {
        return [];
    }

    $ids = array_values(
        array_unique(
            array_filter(
                array_map('intval', $ids)
            )
        )
    );

    if (empty($ids)) {
        return [];
    }

    $admin = $this->isAdmin($user);

    $userId = (int) $user->id;

    $organizationId = (int) (
        $user->organization_id ?? 1
    );

    $model = $type === 'cv'
        ? AtsCandidateCvApproval::class
        : JobBasicDetail::class;

    $columns = $type === 'cv'
        ? [
            'id',
            'job_id',
            'organization_id',
            'requested_by',
        ]
        : [
            'id',
            'recruiter_id',
        ];

    $parents = $model::query()
        ->select($columns)
        ->whereIn('id', $ids)
        ->with([
            'approvalQueries' => function ($query) use ($user) {
                $query->select([
                    'id',
                    'organization_id',
                    'approval_type',
                    'approval_id',
                    'job_id',
                    'status',
                    'raised_by',
                    'requested_by',
                    'tagged_user_ids',
                ])
                ->whereIn(
                    'id',
                    $this->scope($user)->select('id')
                )
                ->orderByDesc('id');
            },
        ])
        ->get();

    $jobIds = $parents
        ->map(fn ($parent) => (int) (
            $type === 'cv'
                ? $parent->job_id
                : $parent->id
        ))
        ->unique()
        ->values()
        ->all();

    $taggedJobIds = AtsJobInternalRecruiterResponsibility::query()
            ->whereIn('job_basic_detail_id', $jobIds)
            ->where('user_id', $userId)
            ->where(
                $type === 'cv'
                    ? 'cv_approval'
                    : 'job_approval',
                true
            )
            ->pluck('job_basic_detail_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

    $owners = $type === 'job'
        ? User::query()
            ->whereIn(
                'id',
                $parents->pluck('recruiter_id')
            )
            ->pluck('organization_id', 'id')
        : collect();

    $result = [];

    foreach ($parents as $parent) {

        $parentId = (int) $parent->id;

        $jobId = (int) (
            $type === 'cv'
                ? $parent->job_id
                : $parent->id
        );

        $parentOrg = (int) (
            $type === 'cv'
                ? $parent->organization_id
                : ($owners->get($parent->recruiter_id) ?? 1)
        );

        $requesterId = (int) (
            $type === 'cv'
                ? $parent->requested_by
                : $parent->recruiter_id
        );

        $isRequester = $requesterId === $userId;

        $isTagged = in_array(
            $jobId,
            $taggedJobIds,
            true
        );

        $queries = $parent->approvalQueries
            ->where('organization_id', $parentOrg)
            ->values();

        $isRaiser = $queries->contains(
            fn ($query) =>
                (int) $query->raised_by === $userId
        );

        $canView = $admin || (
            $organizationId === $parentOrg
            && (
                $isRequester
                || $isTagged
                || $isRaiser
            )
        );

        if (! $canView) {
            $result[$parentId] = null;

            continue;
        }

        $selectedQuery = $queries->first(
            fn ($query) => in_array(
                $query->status,
                ['Open', 'In Progress'],
                true
            )
        ) ?? $queries->first();

        $isActive = $selectedQuery
            && in_array(
                $selectedQuery->status,
                ['Open', 'In Progress'],
                true
            );

        $selectedQueryRaiser = $selectedQuery
            && (int) $selectedQuery->raised_by === $userId;

        $selectedQueryRequester = $selectedQuery
            && (int) $selectedQuery->requested_by === $userId;

        $result[$parentId] = [
            'query_raised' => $queries->isNotEmpty(),

            'query_status' => $selectedQuery?->status,

            'query_count' => $queries->count(),

            'query_id' => $selectedQuery
                ? (int) $selectedQuery->id
                : null,

            'can_reply' => (bool) (
                $isActive && $this->canReplyToQuery($user, $selectedQuery)
            ),

            'can_close' => (bool) (
                $isActive
                && (
                    $admin
                    || $selectedQueryRaiser
                )
            ),
        ];
    }

    return $result;
}

// END: APPROVAL QUERY SECTION

    private function canReplyToQuery(User $user, AtsApprovalQuery $query): bool
    {
        if (! in_array($query->status, ['Open', 'In Progress'], true)) return false;
        if ($this->isAdmin($user)) return true;
        if ((int) ($user->organization_id ?? 1) !== (int) $query->organization_id) return false;
        return (int) $query->raised_by === (int) $user->id
            || (int) $query->requested_by === (int) $user->id
            || in_array((int) $user->id, $this->participants($query->job_id, $query->approval_type, $query->organization_id), true)
            || (int) JobBasicDetail::query()->whereKey($query->job_id)->value('recruiter_id') === (int) $user->id;
    }

    public function singleQueryFlags(User $user, string $type, int $id): ?array
    {
        if (! in_array($type, ['job', 'cv'], true) || $id <= 0) return null;
        $cv = $type === 'cv' ? AtsCandidateCvApproval::query()->find($id) : null;
        if ($type === 'cv' && ! $cv) return null;
        $job = JobBasicDetail::query()->find($cv ? $cv->job_id : $id);
        if (! $job) return null;
        $owner = User::query()->find($job->recruiter_id);
        if (! $owner) return null;
        $org = (int) ($cv ? $cv->organization_id : ($owner->organization_id ?? 1));
        $admin = $this->isAdmin($user);
        $uid = (int) $user->id;
        if (! $admin && (int) ($user->organization_id ?? 1) !== $org) return null;
        $queries = $this->scope($user)
            ->where('job_id', $job->id)
            ->where('approval_type', $type)
            ->when($type === 'cv', fn ($query) => $query->where('approval_id', $id))
            ->orderByDesc('id')->get();
        $flags = $this->listQueryFlags($user, $type, [$id])[$id] ?? null;
        if ($flags === null && $queries->isEmpty() && (int) $job->recruiter_id !== $uid) return null;
        $ids = $queries->flatMap(fn ($q) => array_merge(
            [$q->raised_by, $q->requested_by, $q->closed_by],
            collect($q->conversation ?? [])->pluck('user_id')->all()
        ))->filter()->unique()->values();
        $users = User::query()->whereIn('id', $ids)->get(['id','first_name','last_name'])->keyBy('id');
        $person = function ($id, $fallback = null) use ($users) {
            if (! $id) return null;
            return ['id' => (int) $id, 'name' => $users->get($id)?->full_name ?? $fallback];
        };
       $date = fn ($value) =>
    $this->formatIndiaDateTime($value);
        $jobTagged = $this->participants($job->id, 'job', $org);
        $cvTagged = $this->participants($job->id, 'cv', $org);
        $rows = $queries->map(function ($q) use ($person, $date, $admin, $uid, $job, $jobTagged, $cvTagged) {
            $active = in_array($q->status, ['Open','In Progress'], true);
            $tagged = $q->approval_type === 'cv' ? $cvTagged : $jobTagged;
            return [
                'id' => (int) $q->id, 'query_number' => $q->query_number,
                'approval_type' => $q->approval_type, 'approval_id' => $q->approval_id,
                'job_id' => (int) $q->job_id, 'subject' => $q->subject, 'note' => $q->note,
                'status' => $q->status, 'raised_by' => $person($q->raised_by),
                'requested_by' => $person($q->requested_by), 'raised_at' => $date($q->created_at),
                'is_active' => $active,
                'can_reply' => $active && ($admin || in_array($uid, $tagged, true)
                    || $uid === (int) $q->raised_by || $uid === (int) $q->requested_by || $uid === (int) $job->recruiter_id),
                'can_close' => $active && ($admin || $uid === (int) $q->raised_by),
                'replies' => collect($q->conversation ?? [])->filter(fn ($e) => ($e['action'] ?? null) === 'replied')
                    ->map(function ($e) use ($person, $date) {
                        $p = $person($e['user_id'] ?? null, $e['name'] ?? null);
                        return ['id' => $e['event_id'] ?? null, 'user_id' => $p['id'] ?? null,
                            'name' => $p['name'] ?? null, 'message' => $e['message'] ?? null,
                            'replied_at' => $date($e['datetime'] ?? null)];
                    })->values()->all(),
                'closed_by' => $person($q->closed_by), 'closed_at' => $date($q->closed_at),
                'closing_note' => $q->closing_note,
            ];
        })->values();
        $selected = $rows->first(fn ($q) => $q['is_active']) ?? $rows->first();
        $canRaiseNewQuery = $this->canRaiseNewQuery($user, $type, $id);
        return array_merge($flags ?? [], [
            'job_id' => (int) $job->id,
            'query_raised' => $rows->isNotEmpty(), 'query_status' => $selected['status'] ?? null,
            'query_count' => $rows->count(), 'query_id' => $selected['id'] ?? null,
            'can_reply' => $selected['can_reply'] ?? false, 'can_close' => $selected['can_close'] ?? false,
            'can_raise_query' => $canRaiseNewQuery,
            'can_raise_new_query' => $canRaiseNewQuery,
            'queries' => $rows->all(),
        ]);
    }

    // public function canRaiseNewQuery(User $user, string $type, int $id): bool
    // {
    //     if ($id <= 0 || ! in_array($type, ['job', 'cv'], true)) {
    //         return false;
    //     }

    //     $cv = null;
    //     if ($type === 'cv') {
    //         $cv = AtsCandidateCvApproval::query()->find($id);
    //         if (! $cv || $cv->status !== 'Pending'
    //             || ! in_array($cv->job_source, ['ats_jobs_only', 'ats_posted_workassist_job'], true)) {
    //             return false;
    //         }
    //     }

    //     $job = JobBasicDetail::query()->find($cv ? $cv->job_id : $id);
    //     if (! $job || ($type === 'job' && (int) $job->status_id !== 25)) {
    //         return false;
    //     }

    //     $owner = User::query()->find($job->recruiter_id);
    //     if (! $owner) {
    //         return false;
    //     }

    //     $org = (int) ($cv ? $cv->organization_id : ($owner->organization_id ?? 1));
    //     $requester = (int) ($cv ? $cv->requested_by : $job->recruiter_id);

    //     if (! $this->isAdmin($user)) {
    //         $tagged = $this->participants((int) $job->id, $type, $org);
    //         if ((int) ($user->organization_id ?? 1) !== $org
    //             || ! in_array((int) $user->id, $tagged, true)
    //             || (int) $user->id === $requester
    //             || (int) $user->id === (int) $job->recruiter_id) {
    //             return false;
    //         }
    //     }

    //     return ! AtsApprovalQuery::query()
    //         ->where('organization_id', $org)
    //         ->where('job_id', $job->id)
    //         ->whereIn('status', ['Open', 'In Progress'])
    //         ->exists();
    // }
    public function canRaiseNewQuery(User $user, string $type, int $id): bool
{
    if ($id <= 0 || ! in_array($type, ['job', 'cv'], true)) {
        return false;
    }

    $cv = null;

    if ($type === 'cv') {
        $cv = AtsCandidateCvApproval::query()->find($id);

        if (! $cv || $cv->status !== 'Pending'
            || ! in_array($cv->job_source, ['ats_jobs_only', 'ats_posted_workassist_job'], true)) {
            return false;
        }
    }

    $job = JobBasicDetail::query()->find($cv ? $cv->job_id : $id);

    if (! $job || ($type === 'job' && (int) $job->status_id !== 25)) {
        return false;
    }

    $owner = User::query()->find($job->recruiter_id);

    if (! $owner) {
        return false;
    }

    $org = (int) ($cv ? $cv->organization_id : ($owner->organization_id ?? 1));

    $requester = (int) ($cv ? $cv->requested_by : $job->recruiter_id);

    if (! $this->isAdmin($user)) {
        $tagged = $this->participants((int) $job->id, $type, $org);

        if ((int) ($user->organization_id ?? 1) !== $org
            || ! in_array((int) $user->id, $tagged, true)
            || (int) $user->id === $requester
            || (int) $user->id === (int) $job->recruiter_id) {
            return false;
        }
    }

    return ! AtsApprovalQuery::query()
        ->where('organization_id', $org)
        ->where('job_id', $job->id)
        ->where('approval_type', $type)
        ->when($type === 'cv', fn ($query) => $query->where('approval_id', $id))
        ->whereIn('status', ['Open', 'In Progress'])
        ->exists();
}

public function listQueryDetails(User $user, string $type, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (!$ids) { return []; }
        $key = $type === 'cv' ? 'approval_id' : 'job_id';
        $model = $type === 'cv' ? AtsCandidateCvApproval::class : JobBasicDetail::class;
        $parents = $model::query()->whereIn('id', $ids)->with('approvalQueries')->get();
        $admin = $this->isAdmin($user);
        $org = (int) ($user->organization_id ?? 1);
        $jobIds = $parents->map(fn ($p) => $type === 'cv' ? $p->job_id : $p->id)->unique();
        $tagged = AtsJobInternalRecruiterResponsibility::query()->whereIn('job_basic_detail_id', $jobIds)
            ->where('user_id', $user->id)->where($type === 'cv' ? 'cv_approval' : 'job_approval', true)
            ->pluck('job_basic_detail_id')->map(fn ($id) => (int) $id)->all();
        $owners = $type === 'job' ? User::query()->whereIn('id', $parents->pluck('recruiter_id'))->pluck('organization_id', 'id') : collect();
        $result = [];
        foreach ($parents as $parent) {
            $parentOrg = (int) ($type === 'cv' ? $parent->organization_id : ($owners->get($parent->recruiter_id) ?? 1));
            $all = $parent->approvalQueries->where('organization_id', $parentOrg)->sortByDesc('id')->values();
            $visible = $all->filter(fn ($q) => $admin || ($org === $parentOrg && (
                (int) $q->requested_by === (int) $user->id || (int) $q->raised_by === (int) $user->id
                || in_array((int) $user->id, $q->tagged_user_ids ?? [], true))))->values();
            $rows = $visible->map(function ($q) use ($user, $admin, $tagged, $org) {
                $active = $q->isActive();
                $raiser = (int) $q->raised_by === (int) $user->id;
                $requester = (int) $q->requested_by === (int) $user->id;
                return array_merge($q->only(['id','query_number','approval_type','approval_id','job_id','job_source','external_job_id','candidate_id','external_candidate_id','subject','note','status','raised_by','requested_by','created_at','last_replied_at','closed_at','closed_by','closing_note']), [
                    'created_at' => $this->formatIndiaDateTime(
    $q->created_at
),

'last_replied_at' => $this->formatIndiaDateTime(
    $q->last_replied_at
),

'closed_at' => $this->formatIndiaDateTime(
    $q->closed_at
),

'is_active' => $active,

'can_reply' => $active && $this->canReplyToQuery($user, $q),

'can_close' => $active && ($admin || $raiser),
                ]);
            });
            $active = $all->contains(fn ($q) => $q->isActive());
            $result[$parent->id] = [
                'has_query' => $visible->isNotEmpty(), 'has_active_query' => $active,
                'total_queries' => $visible->count(), 'open_queries' => $visible->where('status','Open')->count(),
                'in_progress_queries' => $visible->where('status','In Progress')->count(),
                'closed_queries' => $visible->where('status','Closed')->count(),
                'latest_query_status' => $visible->first()?->status,
                'is_approval_restricted' => $active, 'queries' => $rows->all(),
            ];
        }
        return $result;
    }

    public function emptyListQueryDetails(): array
    {
        return ['has_query'=>false,'has_active_query'=>false,'total_queries'=>0,'open_queries'=>0,'in_progress_queries'=>0,'closed_queries'=>0,'latest_query_status'=>null,'is_approval_restricted'=>false,'queries'=>[]];
    }

    private function activity(AtsApprovalQuery $query, User $user, string $action): void
    {
        DB::afterCommit(function () use ($query, $user, $action) {
            $org = $query->organization_id;
            $ids = $this->participants($query->job_id, $query->approval_type, $org);
            $recipients = User::query()->where('organization_id', $org)->where('id', '!=', $user->id)
                ->where(function ($q) use ($ids) {
                    $q->whereIn('id', $ids)->orWhere('id', 1)->orWhereHas('roles', fn ($r) => $r->where('name', 'super-admin'));
                })->pluck('id')->all();
            $data = ['query_id' => $query->id, 'approval_type' => $query->approval_type,
                'approval_id' => $query->approval_id, 'job_id' => $query->job_id, 'job_source' => $query->job_source, 'status' => $query->status];
            AtsNotificationService::sendToUsers(userIds: $recipients, module: 'approvals', process: 'approval_query',
                type: $action, title: 'Approval query '.$action, message: $query->subject,
                entityType: 'approval_query', entityId: $query->id, data: $data,
                redirectData: array_merge($data, ['module' => 'approvals', 'screen' => 'approval_queries']),
                organizationId: $org, createdBy: $user->id);
            AuditLogService::log('approvals', 'approval_query', $query->id, $action, $user, $data, $org);
        });
    }

    public function withActionFlags(User $user, AtsApprovalQuery $query): AtsApprovalQuery
    {
        $active = in_array($query->status, ['Open', 'In Progress'], true);
        $admin = $this->isAdmin($user);
        $raiser = (int) $query->raised_by === (int) $user->id;
        $requester = (int) $query->requested_by === (int) $user->id;
        $tagged = $active
            && in_array((int) $user->id, $this->participants(
                $query->job_id, $query->approval_type, $query->organization_id
            ), true);

        $query->setAttribute('is_active', $active);
        $query->setAttribute('can_reply', $active && $this->canReplyToQuery($user, $query));
        $query->setAttribute('can_close', $active && ($admin || $raiser));

        return $query;
    }

    public function hasActiveQueries(int $org, string $type, int $id): bool
    {
        return AtsApprovalQuery::query()->where('organization_id', $org)->where('approval_type', $type)
            ->where($type === 'cv' ? 'approval_id' : 'job_id', $id)->whereIn('status', ['Open','In Progress'])->exists();
    }
}
