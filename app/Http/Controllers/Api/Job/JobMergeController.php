<?php

namespace App\Http\Controllers\Api\Job;

use App\Http\Controllers\Controller;
use App\Models\AtsCommon\AtsJobMapping;
use App\Models\AtsCommon\AtsUserRecruiterMapping;
use App\Models\Job\AtsJobMergeApproval;
use App\Models\Job\AtsJobMergeEvent;
use App\Models\Job\AtsJobMergeGroup;
use App\Models\Job\AtsJobMergeItem;
use App\Models\Job\JobBasicDetail;
use App\Models\User;
use App\Services\AtsNotificationService;
use App\Services\AuditLogService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class JobMergeController extends Controller
{
    private function identity(JobBasicDetail $job, int $org): array
    {
        $owner = User::query()->whereKey($job->recruiter_id)->where('organization_id', $org)->first();
        if (!$owner) {
            throw ValidationException::withMessages(['jobs' => 'A selected job has no valid owner in your organization.']);
        }
        $mapping = AtsUserRecruiterMapping::query()->where('organization_id', $org)
            ->where('ats_user_id', $owner->id)->where('external_platform', 'workassist')->first();
        return [$owner->id, $mapping?->external_recruiter_id];
    }

    private function notify(int $recipient, AtsJobMergeGroup $group, string $process, string $title, ?string $message = null, ?int $approvalId = null): void
    {
        // Approval-related notifications must go only to a recruiter assigned to this group.
        if ($approvalId !== null) {
            $assigned = $group->approvals()->whereKey($approvalId)
                ->where('approver_ats_user_id', $recipient)->exists();
            if (! $assigned) return;
        }
        AtsNotificationService::send(
            userId: $recipient, module: 'job_merging', process: $process, type: 'info',
            title: $title, message: $message, entityType: 'job_merge_group', entityId: $group->id,
            data: ['merge_group_id' => $group->id, 'approval_id' => $approvalId, 'status' => $group->status],
            redirectData: ['module' => 'job_merging', 'screen' => $approvalId ? 'merge_approval_details' : 'merge_request_details',
                'merge_group_id' => $group->id, 'approval_id' => $approvalId,
                'redirect_url' => $approvalId !== null
                    ? '/job-merging/requests/' . $group->id . '?approval_id=' . $approvalId
                    : '/job-merging/requests/' . $group->id],
            organizationId: $group->organization_id, createdBy: $group->requested_by
        );
    }

    private function event(AtsJobMergeGroup $group, User $actor, string $action, ?string $oldStatus, array $meta = []): void
    {
        $mapping = AtsUserRecruiterMapping::query()->where('organization_id', $group->organization_id)
            ->where('ats_user_id', $actor->id)->where('external_platform', 'workassist')->first();
        AtsJobMergeEvent::create([
            'merge_group_id' => $group->id, 'actor_ats_user_id' => $actor->id,
            'actor_external_recruiter_id' => $mapping?->external_recruiter_id,
            'action' => $action, 'old_status' => $oldStatus, 'new_status' => $group->status,
            'metadata' => $meta, 'created_at' => now(),
        ]);
    }

    private function audit(AtsJobMergeGroup $group, User $actor, string $action, array $data = []): void
    {
        AuditLogService::log('job_merging', 'job_merge_group', $group->id, $action, $actor, $data, $group->organization_id);
    }

    // Same matching formula and weights used by suggestions().
    private function calculateMergeMatchScore(JobBasicDetail $primary, JobBasicDetail $candidate): float
    {
        $normalize = static function ($value): string {
            $value = mb_strtolower(trim(strip_tags((string) ($value ?? ''))));
            return trim(preg_replace('/\\s+/u', ' ', preg_replace('/[^\\p{L}\\p{N}]+/u', ' ', $value)));
        };
        $tokens = static function ($value) use ($normalize): array {
            $words = preg_split('/\\s+/u', $normalize($value), -1, PREG_SPLIT_NO_EMPTY);
            $stop = ['the','and','for','with','from','that','this','are','you','our','will','have','has','your','job','work','role','experience','years','candidate','required','skills','should','must','of','to','in','a','an','is','on','or','at','be','as','by'];
            return array_values(array_unique(array_filter($words, static fn ($w) => mb_strlen($w) >= 3 && !in_array($w, $stop, true))));
        };
        $overlap = static function (array $a, array $b): float {
            if (!$a || !$b) return 0.0;
            return count(array_intersect($a, $b)) / max(count($a), count($b));
        };
        $fields = static function (JobBasicDetail $job) use ($normalize, $tokens): array {
            $skills = $job->preferredSkill->pluck('name')->filter()->map($normalize)->values()->all();
            $extra = preg_split('/[,;|\\n]+/u', (string) ($job->skills_other ?? ''), -1, PREG_SPLIT_NO_EMPTY);
            foreach ($extra as $skill) { $skill = $normalize($skill); if ($skill !== '') $skills[] = $skill; }
            $skills = array_values(array_unique($skills));
            return [
                'title' => $normalize($job->job_title),
                'industry' => (int) ($job->industry_id ?? 0),
                'locations' => $job->jobLocation->pluck('id')->map(fn ($v) => (int) $v)->all(),
                'location_names' => $job->jobLocation->pluck('name')->values()->all(),
                'company' => $normalize(data_get($job, 'companyDetail.company.company_name')),
                'company_name' => data_get($job, 'companyDetail.company.company_name'),
                'skills' => $skills,
                'description' => (string) (data_get($job, 'primaryResponsibilityDetail.job_description') ?? ''),
                'description_tokens' => $tokens(data_get($job, 'primaryResponsibilityDetail.job_description')),
            ];
        };
        $p = $fields($primary);
        $f = $fields($candidate);
            $titleScore = 0.0;
            if ($p['title'] !== '' && $f['title'] !== '') {
                $titleScore = $p['title'] === $f['title'] ? 1.0 :
                    (str_contains($p['title'], $f['title']) || str_contains($f['title'], $p['title']) ? 0.8 : $overlap($tokens($p['title']), $tokens($f['title'])));
            }
            $industryScore = $p['industry'] > 0 && $p['industry'] === $f['industry'] ? 1.0 : 0.0;
            $locationScore = $overlap($p['locations'], $f['locations']);
            $companyScore = $p['company'] !== '' && $f['company'] !== '' ?
                ($p['company'] === $f['company'] ? 1.0 : (str_contains($p['company'], $f['company']) || str_contains($f['company'], $p['company']) ? 0.7 : 0.0)) : 0.0;
            $skillHits = [];
            foreach ($p['skills'] as $left) {
                foreach ($f['skills'] as $right) {
                    if ($left === $right || (mb_strlen($left) >= 3 && mb_strlen($right) >= 3 &&
                        (str_contains($left, $right) || str_contains($right, $left)))) {
                        $skillHits[] = $left;
                        break;
                    }
                }
            }
            $skillHits = array_values(array_unique($skillHits));
            $skillScore = ($p['skills'] && $f['skills']) ? count($skillHits) / max(count($p['skills']), count($f['skills'])) : 0.0;
            $descriptionScore = $overlap($p['description_tokens'], $f['description_tokens']);
            $breakdown = [
                'job_title' => round($titleScore * 20, 2),
                'industry' => round($industryScore * 15, 2),
                'location' => round($locationScore * 15, 2),
                'company' => round($companyScore * 10, 2),
                'skills' => round($skillScore * 25, 2),
                'job_description' => round($descriptionScore * 15, 2),
            ];
            $score = round(array_sum($breakdown), 2);
        return $score;
    }

    public function store(Request $request)
    {
        $actor = $request->user();
        $v = Validator::make($request->all(), [
            'id' => 'nullable|integer|min:1',
            'jobs' => 'required|array|min:2|max:100',
            'jobs.*.job_id' => 'required|integer|min:1|distinct',
            'jobs.*.job_source' => 'required|in:ats_jobs_only,ats_posted_workassist_job',
            'primary_job_id' => 'required|integer|min:1',
            'remarks' => 'nullable|string|max:3000',
        ]);
        if ($v->fails()) return response()->json(['status' => 422, 'message' => 'Invalid data provided.', 'data' => $v->errors()], 422);
        $org = (int) $actor->organization_id;
        $jobsInput = collect($request->input('jobs'));
        if (!$jobsInput->contains(fn ($j) => (int) $j['job_id'] === (int) $request->primary_job_id)) {
            return response()->json(['status' => 422, 'message' => 'Primary job must be among selected jobs.', 'data' => null], 422);
        }
        try {
            $group = DB::transaction(function () use ($actor, $org, $request, $jobsInput) {
                $editing = $request->filled('id');
                $existing = null;
                if ($editing) {
                    $existing = AtsJobMergeGroup::query()
                        ->whereKey((int) $request->input('id'))
                        ->where('organization_id', $org)
                        ->where('requested_by', $actor->id)
                        ->lockForUpdate()->first();
                    if (!$existing) throw ValidationException::withMessages(['id' => 'Merge request not found or not owned by you.']);
                    if ($existing->status !== 'pending') throw ValidationException::withMessages(['id' => 'Only pending merge requests can be updated.']);
                    if ($existing->approvals()->where('status', '!=', 'pending')->exists()) {
                        throw ValidationException::withMessages(['id' => 'Cannot edit a merge request after an approval decision.']);
                    }
                }
                $ids = $jobsInput->pluck('job_id')->map(fn ($x) => (int) $x)->all();
                $jobs = JobBasicDetail::query()->whereIn('id', $ids)->with([
                    'jobLocation' => function ($query) {
                        $query->select('ats_master_cities.id', 'ats_master_cities.city_name as name');
                    },
                    'preferredSkill:id,name',
                    'companyDetail.company:id,company_name',
                    'primaryResponsibilityDetail',
                ])->get()->keyBy('id');
                if ($jobs->count() !== count($ids)) throw ValidationException::withMessages(['jobs' => 'One or more ATS jobs do not exist.']);
                $items = []; $owners = [];
                foreach ($jobsInput as $entry) {
                    $job = $jobs->get((int) $entry['job_id']);
                    $mapping = AtsJobMapping::query()->where('ats_job_id', $job->id)
                        ->where('organization_id', $org)->where('external_platform', 'workassist')->first();
                    if ($entry['job_source'] === 'ats_posted_workassist_job' && !$mapping) {
                        throw ValidationException::withMessages(['jobs' => "ATS job {$job->id} has no Workassist mapping."]);
                    }
                    if ($entry['job_source'] === 'ats_jobs_only' && $mapping) {
                        throw ValidationException::withMessages(['jobs' => "ATS job {$job->id} is posted to Workassist; use ats_posted_workassist_job."]);
                    }
                    [$ownerId, $externalOwnerId] = $this->identity($job, $org);
                    $key = 'ats:' . $job->id;
                    // Only one active or pending merge membership per canonical job.
                    $conflict = AtsJobMergeItem::query()->where('job_key', $key)
                        ->whereHas('group', fn ($q) => $q->whereIn('status', ['pending', 'active'])
                            ->when($existing, fn ($g) => $g->where('id', '!=', $existing->id)))->exists();
                    if ($conflict) throw ValidationException::withMessages(['jobs' => "Job {$job->id} is already in a pending or active merge."]);
                    $items[] = [
                        'job_source' => $entry['job_source'], 'job_id' => $job->id,
                        'external_job_id' => $mapping?->external_job_id, 'job_key' => $key,
                        'owner_ats_user_id' => $ownerId, 'owner_external_recruiter_id' => $externalOwnerId,
                        'is_primary' => $job->id === (int) $request->primary_job_id,
                        'match_score' => $job->id === (int) $request->primary_job_id
                            ? 100.0
                            : $this->calculateMergeMatchScore($jobs->get((int) $request->primary_job_id), $job),
                    ];
                    if ($ownerId !== (int) $actor->id) $owners[$ownerId] = $externalOwnerId;
                }
                if ($existing) {
                    $group = $existing;
                    $group->update([
                        'status' => count($owners) ? 'pending' : 'active',
                        'required_approvals' => count($owners), 'approved_approvals' => 0,
                        'activated_at' => count($owners) ? null : now(),
                        'request_remarks' => $request->input('remarks'),
                    ]);
                    $group->items()->delete();
                    $group->approvals()->delete();
                } else {
                    $group = AtsJobMergeGroup::create([
                        'organization_id' => $org, 'requested_by' => $actor->id,
                        'status' => count($owners) ? 'pending' : 'active',
                        'required_approvals' => count($owners), 'approved_approvals' => 0,
                        'activated_at' => count($owners) ? null : now(),
                        'request_remarks' => $request->input('remarks'),
                    ]);
                }
                foreach ($items as $item) $group->items()->create($item);
                foreach ($owners as $ownerId => $externalOwnerId) {
                    $group->approvals()->create([
                        'approver_ats_user_id' => $ownerId,
                        'approver_external_recruiter_id' => $externalOwnerId,
                        'approver_key' => 'ats:' . $ownerId, 'status' => 'pending',
                    ]);
                }
                $this->event($group, $actor, $editing ? 'updated' : 'created', $editing ? 'pending' : null, ['job_keys' => array_column($items, 'job_key'), 'required_approvals' => count($owners)]);
                return $group;
            }, 3);
        } catch (ValidationException $e) {
            return response()->json(['status' => 422, 'message' => 'Merge request could not be saved.', 'data' => $e->errors()], 422);
        }
        $this->audit($group, $actor, $request->filled('id') ? 'updated' : 'created', ['status' => $group->status, 'required_approvals' => $group->required_approvals]);
        foreach ($group->approvals as $approval) {
            $this->notify($approval->approver_ats_user_id, $group, 'job_merge_approval_requested', 'Job merge approval requested',
                'Another recruiter requested to merge jobs owned by you.', $approval->id);
        }
        if ($group->status === 'active') $this->audit($group, $actor, 'activated', ['reason' => 'all_jobs_owned_by_requester']);
        return response()->json(['status' => $request->filled('id') ? 200 : 201, 'message' => $group->status === 'active' ? 'Jobs merged successfully.' : 'Merge approval requests sent.',
            'data' => $group->load(['items', 'approvals'])], $request->filled('id') ? 200 : 201);
    }

    public function decision(Request $request, int $id)
    {
        $actor = $request->user();
        $v = Validator::make($request->all(), ['decision' => 'required|in:approved,rejected',
            'remarks' => 'required_if:decision,rejected|nullable|string|max:3000']);
        if ($v->fails()) return response()->json(['status' => 422, 'message' => 'Invalid data provided.', 'data' => $v->errors()], 422);
        try {
            $result = DB::transaction(function () use ($id, $actor, $request) {
                $approval = AtsJobMergeApproval::query()->whereKey($id)->lockForUpdate()->firstOrFail();
                $group = AtsJobMergeGroup::query()->whereKey($approval->merge_group_id)->lockForUpdate()->firstOrFail();
                abort_unless((int) $group->organization_id === (int) $actor->organization_id, 403);
                abort_unless((int) $approval->approver_ats_user_id === (int) $actor->id, 403);
                if ($group->status !== 'pending' || $approval->status !== 'pending') {
                    throw ValidationException::withMessages(['decision' => 'This approval is no longer pending.']);
                }
                $approval->update(['status' => $request->decision, 'remarks' => $request->remarks, 'decided_at' => now()]);
                $old = $group->status;
                if ($request->decision === 'rejected') {
                    $group->update(['status' => 'rejected', 'rejected_at' => now()]);
                } else {
                    $approved = $group->approvals()->where('status', 'approved')->count();
                    $changes = ['approved_approvals' => $approved];
                    if ($approved === (int) $group->required_approvals) {
                        $changes += ['status' => 'active', 'activated_at' => now()];
                    }
                    $group->update($changes);
                }
                $this->event($group, $actor, $request->decision, $old, ['approval_id' => $approval->id, 'remarks' => $request->remarks]);
                if ($old !== $group->status) $this->event($group, $actor, $group->status === 'active' ? 'activated' : 'rejected_group', $old);
                return [$group, $approval];
            }, 3);
        } catch (ValidationException $e) {
            return response()->json(['status' => 422, 'message' => 'Approval failed.', 'data' => $e->errors()], 422);
        }
        [$group, $approval] = $result;
        $this->audit($group, $actor, $request->decision, ['approval_id' => $approval->id, 'remarks' => $request->remarks, 'status' => $group->status]);
        if ($group->status === 'active') $this->audit($group, $actor, 'activated');
        $this->notify($group->requested_by, $group, 'job_merge_' . $request->decision,
            'Job merge approval ' . $request->decision, 'A recruiter has responded to your merge request.');
        if ($group->status === 'active') $this->notify($group->requested_by, $group, 'job_merge_activated', 'Job merge activated');
        
        return response()->json(['status' => 200, 'message' => 'Decision saved.', 'data' => $group->load(['items', 'approvals'])]);
    }
    public function jobDetails(Request $request, int $id, int $jobId)
{
    $actor = $request->user();

    $group = AtsJobMergeGroup::query()
        ->where('organization_id', $actor->organization_id)
        ->where(function ($query) use ($actor) {
            $query->where('requested_by', $actor->id)
                ->orWhereHas('approvals', function ($approval) use ($actor) {
                    $approval->where('approver_ats_user_id', $actor->id);
                });
        })
        ->findOrFail($id);

    $item = $group->items()
        ->where('job_id', $jobId)
        ->firstOrFail();

    $job = JobBasicDetail::query()
       
        ->with([
            'industry:id,name',
            'jobLocation' => function ($query) {
                $query->select(
                    'ats_master_cities.id',
                    'ats_master_cities.city_name as name'
                );
            },
            'preferredSkill:id,name',
            'companyDetail.company:id,company_name',
            'primaryResponsibilityDetail',
            'atsRecruiter:id,first_name,last_name',
            'workassistMapping',
        ])
        ->findOrFail($item->job_id);

    $this->audit($group, $actor, 'job_viewed', ['job_id' => $item->job_id]);
    return response()->json([
        'status' => 200,
        'message' => 'Merge job details fetched.',
        'data' => [
            'merge_group_id' => $group->id,
            'merge_status' => $group->status,

            'job_id' => $item->job_id,
            'external_job_id' => $item->external_job_id,
            'job_source' => $item->job_source,

            'is_primary' => (bool) $item->is_primary,
            'match_score' => $item->match_score,

            'job_details' => [
                'job_title' => $job->job_title,
                'industry_id' => $job->industry_id,
                'industry_name' => $job->industry?->name,
                'company_name' => data_get(
                    $job,
                    'companyDetail.company.company_name'
                ),
                'locations' => $job->jobLocation
                    ->pluck('name')
                    ->values()
                    ->all(),
                'skills' => $job->preferredSkill
                    ->pluck('name')
                    ->values()
                    ->all(),
                'primary_responsibility_details' =>
                    $job->primaryResponsibilityDetail,
            ],

            'recruiter_details' => [
                'ats_user_id' => $item->owner_ats_user_id,
                'external_recruiter_id' =>
                    $item->owner_external_recruiter_id,
                'name' => trim(
                    ($job->atsRecruiter?->first_name ?? '') . ' ' .
                    ($job->atsRecruiter?->last_name ?? '')
                ),
            ],
        ],
    ], 200);
}
public function destroy(Request $request, int $id)
{
    $actor = $request->user();

    $group = AtsJobMergeGroup::query()
        ->where('organization_id', $actor->organization_id)
        ->findOrFail($id);

    // Only request creator can delete.
    if ((int) $group->requested_by !== (int) $actor->id) {
        return response()->json([
            'status' => 403,
            'message' => 'Only the request creator can delete this merge request.',
            'data' => null,
        ], 403);
    }

    // Do not delete active merge groups.
    if (! in_array($group->status, [
        'pending',
        'cancelled',
        'rejected',
    ], true)) {
        return response()->json([
            'status' => 422,
            'message' => 'Only pending, cancelled or rejected merge requests can be deleted.',
            'data' => null,
        ], 422);
    }

    try {
        return \Illuminate\Support\Facades\DB::transaction(
            function () use ($group, $actor) {
                $this->audit($group, $actor, 'deleted', [
                    'status' => $group->status,
                    'job_ids' => $group->items()->pluck('job_id')->all(),
                    'approver_ats_user_ids' => $group->approvals()->pluck('approver_ats_user_id')->all(),
                ]);

                // Remove related approval records.
                $group->approvals()->delete();

                // Remove related selected jobs.
                $group->items()->delete();

                // Remove related events if relation exists.
                // Preserve audit history separately if required.
                if (method_exists($group, 'events')) {
                    $group->events()->delete();
                }

                // Delete merge request.
                $group->delete();

                return response()->json([
                    'status' => 200,
                    'message' => 'Merge request deleted successfully.',
                    'data' => [
                        'id' => $group->id,
                        'deleted' => true,
                    ],
                ], 200);
            }
        );
    } catch (\Throwable $e) {

        \Illuminate\Support\Facades\Log::error(
            'Job merge request delete failed.',
            [
                'merge_group_id' => $id,
                'user_id' => $actor->id,
                'error' => $e->getMessage(),
            ]
        );

        return response()->json([
            'status' => 500,
            'message' => 'Unable to delete merge request.',
            'data' => null,
        ], 500);
    }
}
    private function attachMergeJobDetails($groups): void
    {
        $collection = $groups instanceof \Illuminate\Support\Collection ? $groups : collect([$groups]);
        $ids = $collection->flatMap(fn ($group) => $group->items->pluck('job_id'))->unique()->values()->all();
        if (!$ids) return;
        $jobs = JobBasicDetail::query()->whereIn('id', $ids)->with([
            'industry:id,name',
            'jobLocation' => fn ($q) => $q->select('ats_master_cities.id', 'ats_master_cities.city_name as name'),
            'preferredSkill:id,name', 'companyDetail.company:id,company_name',
            'primaryResponsibilityDetail', 'atsRecruiter:id,first_name,last_name',
        ])->get()->keyBy('id');
        $recruiterIds = $collection->flatMap(fn ($g) => $g->items->pluck('owner_ats_user_id'))
            ->merge($collection->pluck('requested_by'))->unique()->values()->all();
        $recruiters = User::query()->whereIn('id', $recruiterIds)
            ->whereIn('organization_id', $collection->pluck('organization_id')->unique()->all())
            ->get()->keyBy('id');
        foreach ($collection as $group) {
            $requester = $recruiters->get((int) $group->requested_by);
            $group->setAttribute('requester_details', $requester ? [
                'id' => (int) $requester->id,
                'name' => trim($requester->first_name . ' ' . $requester->last_name),
                'email' => $requester->email,
            ] : null);
            foreach ($group->items as $item) {
                $job = $jobs->get((int) $item->job_id);
                $recruiter = $recruiters->get((int) $item->owner_ats_user_id);
                $item->setAttribute('recruiter_details', $recruiter ? [
                    'ats_user_id' => (int) $recruiter->id,
                    'external_recruiter_id' => $item->owner_external_recruiter_id,
                    'name' => trim($recruiter->first_name . ' ' . $recruiter->last_name),
                    'email' => $recruiter->email,
                ] : null);
                $item->setAttribute('job_details', $job ? [
                    'job_id' => (int) $job->id,
                    'external_job_id' => $item->external_job_id,
                    'job_source' => $item->job_source,
                    'job_title' => $job->job_title,
                    'industry_id' => $job->industry_id,
                    'industry_name' => $job->industry?->name,
                    'location_names' => $job->jobLocation->pluck('name')->values()->all(),
                    'company_name' => data_get($job, 'companyDetail.company.company_name'),
                    'skills' => $job->preferredSkill->pluck('name')->values()->all(),
                    'skills_other' => $job->skills_other,
                    'job_description' => data_get($job, 'primaryResponsibilityDetail.job_description'),
                    'recruiter_id' => (int) $job->recruiter_id,
                    'recruiter_name' => trim(($job->atsRecruiter?->first_name ?? '') . ' ' . ($job->atsRecruiter?->last_name ?? '')),
                    'is_primary' => (bool) $item->is_primary,
                    'match_percentage' => $item->match_score,
                ] : null);
            }
        }
    }

    public function index(Request $request)
    {
        $actor = $request->user();
        $query = AtsJobMergeGroup::query()->where('organization_id', $actor->organization_id)
            ->where(function ($q) use ($actor) {
                $q->where('requested_by', $actor->id)->orWhereHas('approvals', fn ($a) => $a->where('approver_ats_user_id', $actor->id));
            });
        if ($request->filled('status')) $query->where('status', $request->status);
        $groups = $query->with(['items', 'approvals'])->latest()->paginate(min(100, max(1, (int) $request->input('per_page', 10))));
        $this->attachMergeJobDetails($groups->getCollection());
        foreach ($groups->getCollection() as $group) {
            $this->audit($group, $actor, 'listed');
        }
        return response()->json(['status' => 200, 'message' => 'Merge requests fetched.', 'data' => $groups]);
    }

    public function show(Request $request, int $id)
    {
        $actor = $request->user();
        $group = AtsJobMergeGroup::query()->whereKey($id)->where('organization_id', $actor->organization_id)
            ->where(fn ($q) => $q->where('requested_by', $actor->id)
                ->orWhereHas('approvals', fn ($a) => $a->where('approver_ats_user_id', $actor->id)))
            ->with(['items', 'approvals', 'events'])->firstOrFail();
        $this->attachMergeJobDetails($group);
        $this->audit($group, $actor, 'viewed');
        return response()->json(['status' => 200, 'message' => 'Merge details fetched.', 'data' => $group]);
    }

    public function cancel(Request $request, int $id)
    {
        $actor = $request->user();
        try {
        $group = DB::transaction(function () use ($actor, $id) {
            $group = AtsJobMergeGroup::query()->whereKey($id)->where('organization_id', $actor->organization_id)->lockForUpdate()->firstOrFail();
            abort_unless((int) $group->requested_by === (int) $actor->id, 403);
            if ($group->status !== 'pending') throw ValidationException::withMessages(['status' => 'Only pending requests can be cancelled.']);
            $group->update(['status' => 'cancelled', 'cancelled_at' => now()]);
            $this->event($group, $actor, 'cancelled', 'pending');
            return $group;
        });
        } catch (ValidationException $e) {
            return response()->json(['status' => 422, 'message' => 'Cancellation failed.', 'data' => $e->errors()], 422);
        }
        $this->audit($group, $actor, 'cancelled');
        foreach ($group->approvals()->where('status', 'pending')->get() as $approval) {
            $this->notify($approval->approver_ats_user_id, $group, 'job_merge_cancelled', 'Job merge request cancelled', null, $approval->id);
        }
        return response()->json(['status' => 200, 'message' => 'Merge request cancelled.', 'data' => $group]);
    }

    /**
     * GET /api/job-merging/suggestions?job_id=123&min_match=20&per_page=10&page=1
     * ATS and ATS-posted jobs; WA-only requires verified remote job fields/owner.
     */
    public function suggestions(Request $request)
    {
        try {
        $validator = Validator::make($request->all(), [
            'job_id' => 'required|integer|min:1',
            'min_match' => 'nullable|numeric|min:0|max:100',
            'per_page' => 'nullable|integer|min:1|max:100',
            'page' => 'nullable|integer|min:1',
            'search' => 'nullable|string|max:200',
        ]);
        if ($validator->fails()) {
            return response()->json(['status' => 422, 'message' => 'Invalid data provided.', 'data' => $validator->errors()], 422);
        }

        $actor = $request->user();
        $org = (int) $actor->organization_id;
        $id = (int) $request->job_id;
        $ownerIds = User::query()->where('organization_id', $org)->pluck('id')->all();
        $relations = [
            'industry:id,name',
            'jobLocation' => function ($query) {
                $query->select('ats_master_cities.id', 'ats_master_cities.city_name as name');
            },
            'preferredSkill:id,name',
            'companyDetail.company:id,company_name',
            'primaryResponsibilityDetail',
            'atsRecruiter:id,first_name,last_name',
            'workassistMapping',
        ];
        $base = JobBasicDetail::query()->whereIn('recruiter_id', $ownerIds);
        $primary = (clone $base)->with($relations)->find($id);
        if (!$primary) {
            return response()->json(['status' => 404, 'message' => 'Job not found in your organization.', 'data' => null], 404);
        }

        $normalize = static function ($value): string {
            $value = mb_strtolower(trim(strip_tags((string) ($value ?? ''))));
            return trim(preg_replace('/\\s+/u', ' ', preg_replace('/[^\\p{L}\\p{N}]+/u', ' ', $value)));
        };
        $tokens = static function ($value) use ($normalize): array {
            $words = preg_split('/\\s+/u', $normalize($value), -1, PREG_SPLIT_NO_EMPTY);
            $stop = ['the','and','for','with','from','that','this','are','you','our','will','have','has','your','job','work','role','experience','years','candidate','required','skills','should','must','of','to','in','a','an','is','on','or','at','be','as','by'];
            return array_values(array_unique(array_filter($words, static fn ($w) => mb_strlen($w) >= 3 && !in_array($w, $stop, true))));
        };
        $overlap = static function (array $a, array $b): float {
            if (!$a || !$b) return 0.0;
            return count(array_intersect($a, $b)) / max(count($a), count($b));
        };
        $fields = static function (JobBasicDetail $job) use ($normalize, $tokens): array {
            $skills = $job->preferredSkill->pluck('name')->filter()->map($normalize)->values()->all();
            $extra = preg_split('/[,;|\\n]+/u', (string) ($job->skills_other ?? ''), -1, PREG_SPLIT_NO_EMPTY);
            foreach ($extra as $skill) { $skill = $normalize($skill); if ($skill !== '') $skills[] = $skill; }
            $skills = array_values(array_unique($skills));
            return [
                'title' => $normalize($job->job_title),
                'industry' => (int) ($job->industry_id ?? 0),
                'locations' => $job->jobLocation->pluck('id')->map(fn ($v) => (int) $v)->all(),
                'location_names' => $job->jobLocation->pluck('name')->values()->all(),
                'company' => $normalize(data_get($job, 'companyDetail.company.company_name')),
                'company_name' => data_get($job, 'companyDetail.company.company_name'),
                'skills' => $skills,
                'description' => (string) (data_get($job, 'primaryResponsibilityDetail.job_description') ?? ''),
                'description_tokens' => $tokens(data_get($job, 'primaryResponsibilityDetail.job_description')),
            ];
        };
        $p = $fields($primary);
        $primaryMapping = $primary->workassistMapping;
        $primaryInfo = [
            'job_id' => (int) $primary->id,
            'external_job_id' => $primaryMapping?->external_job_id ? (int) $primaryMapping->external_job_id : null,
            'job_source' => $primaryMapping?->external_job_id ? 'ats_posted_workassist_job' : 'ats_jobs_only',
            'job_title' => $primary->job_title,
            'job_description' => $p['description'],
        ];

        $search = trim((string) $request->input('search', ''));
        $query = (clone $base)->where('id', '!=', $id);
        if ($search !== '') $query->where('job_title', 'like', '%' . addcslashes($search, '%_\\') . '%');
        // Capped scan to avoid loading an unbounded cross-recruiter job pool.
        // Larger installations should use a search index/candidate prefilter.
        $candidates = $query->with($relations)->orderByDesc('id')->limit(2000)->get();
        $threshold = (float) $request->input('min_match', 20);
        $matches = [];
        foreach ($candidates as $job) {
            $f = $fields($job);
            $titleScore = 0.0;
            if ($p['title'] !== '' && $f['title'] !== '') {
                $titleScore = $p['title'] === $f['title'] ? 1.0 :
                    (str_contains($p['title'], $f['title']) || str_contains($f['title'], $p['title']) ? 0.8 : $overlap($tokens($p['title']), $tokens($f['title'])));
            }
            $industryScore = $p['industry'] > 0 && $p['industry'] === $f['industry'] ? 1.0 : 0.0;
            $locationScore = $overlap($p['locations'], $f['locations']);
            $companyScore = $p['company'] !== '' && $f['company'] !== '' ?
                ($p['company'] === $f['company'] ? 1.0 : (str_contains($p['company'], $f['company']) || str_contains($f['company'], $p['company']) ? 0.7 : 0.0)) : 0.0;
            $skillHits = [];
            foreach ($p['skills'] as $left) {
                foreach ($f['skills'] as $right) {
                    if ($left === $right || (mb_strlen($left) >= 3 && mb_strlen($right) >= 3 &&
                        (str_contains($left, $right) || str_contains($right, $left)))) {
                        $skillHits[] = $left;
                        break;
                    }
                }
            }
            $skillHits = array_values(array_unique($skillHits));
            $skillScore = ($p['skills'] && $f['skills']) ? count($skillHits) / max(count($p['skills']), count($f['skills'])) : 0.0;
            $descriptionScore = $overlap($p['description_tokens'], $f['description_tokens']);
            $breakdown = [
                'job_title' => round($titleScore * 20, 2),
                'industry' => round($industryScore * 15, 2),
                'location' => round($locationScore * 15, 2),
                'company' => round($companyScore * 10, 2),
                'skills' => round($skillScore * 25, 2),
                'job_description' => round($descriptionScore * 15, 2),
            ];
            $score = round(array_sum($breakdown), 2);
            if ($score < $threshold) continue;
            $mapping = $job->workassistMapping;
            $source = $mapping?->external_job_id ? 'ats_posted_workassist_job' : 'ats_jobs_only';
            $matches[] = [
                'job_id' => (int) $job->id,
                'external_job_id' => $mapping?->external_job_id ? (int) $mapping->external_job_id : null,
                'job_source' => $source,
                'job_title' => $job->job_title,
                'industry_id' => $job->industry_id,
                'industry_name' => $job->industry?->name,
                'location_names' => $f['location_names'],
                'company_name' => $f['company_name'],
                'skills' => $f['skills'],
                'job_description' => $f['description'],
                'recruiter_id' => (int) $job->recruiter_id,
                'recruiter_name' => trim(($job->atsRecruiter?->first_name ?? '') . ' ' . ($job->atsRecruiter?->last_name ?? '')),
                'match_percentage' => $score,
                'match_breakdown' => $breakdown,
                'matched_skills' => $skillHits,
                'already_in_merge' => AtsJobMergeItem::query()->where('job_key', 'ats:' . $job->id)
                    ->whereHas('group', fn ($q) => $q->whereIn('status', ['pending', 'active']))->exists(),
            ];
        }
        usort($matches, static fn ($a, $b) => ($b['match_percentage'] <=> $a['match_percentage']) ?: ($b['job_id'] <=> $a['job_id']));
        $page = max(1, (int) $request->input('page', 1));
        $perPage = min(100, max(1, (int) $request->input('per_page', 10)));
        $total = count($matches);
        // Suggestions is a read-only search without a merge group yet.
        // Audit it against the primary job rather than creating a fictitious merge group.
        AuditLogService::log('job_merging', 'job_basic_detail', $primary->id, 'suggestions_viewed', $actor,
            ['job_id' => $primary->id, 'result_count' => $total], $org);
        return response()->json([
            'status' => 200,
            'message' => 'Job merge suggestions fetched.',
            'data' => [
                'primary_job' => $primaryInfo,
                'matching_weights' => ['job_title' => 20, 'industry' => 15, 'location' => 15, 'company' => 10, 'skills' => 25, 'job_description' => 15],
                'jobs' => array_slice($matches, ($page - 1) * $perPage, $perPage),
                'pagination' => ['current_page' => $page, 'per_page' => $perPage, 'total' => $total, 'last_page' => max(1, (int) ceil($total / $perPage))],
                'scope' => 'ats_and_ats_posted_workassist',
                'scan_limit' => 2000,
                'scan_truncated' => $candidates->count() === 2000,
            ],
        ]);
        } catch (\Throwable $e) {
            return response()->json([
                'status' => 500,
                'message' => 'Unable to fetch job merge suggestions.',
                'data' => ['error' => $e->getMessage()],
            ], 500);
        }
    }

}
