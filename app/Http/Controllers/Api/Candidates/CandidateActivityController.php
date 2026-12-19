<?php

namespace App\Http\Controllers\Api\Candidates;

use App\Http\Controllers\Controller;
use App\Models\Candidates\AtsCandidateActivity;
use App\Models\Candidates\CandidatePipelineMapping;
use App\Services\CandidateActivityLogger;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class CandidateActivityController extends Controller
{
    public function index(Request $request, $mappingId)
    {
        try {
            $validator = Validator::make($request->all(), [
                'activity_type' => 'nullable|string|max:100',
                'from_date' => 'nullable|date',
                'to_date' => 'nullable|date',
                'per_page' => 'nullable|integer|min:1|max:100',
            ]);

            if ($validator->fails()) {
                return response()->json(
                    data_res(201, Config::get('api_messages.invalid'), $validator->errors()),
                    201
                );
            }

            $mapping = $this->authorizedMapping($request, $mappingId);

            if (! $mapping) {
                return response()->json(data_res(404, 'Candidate pipeline mapping not found.', null), 404);
            }

            $query = AtsCandidateActivity::with([
                'actor:id,first_name,last_name,email',
                'fromStage:id,name,slug',
                'toStage:id,name,slug',
                'pipelineStage:id,name,slug',
            ])->where('candidate_pipeline_mapping_id', $mapping->id);

            if ($request->filled('activity_type')) {
                $query->where('activity_type', $request->activity_type);
            }

            if ($request->filled('from_date')) {
                $query->whereDate('occurred_at', '>=', $request->from_date);
            }

            if ($request->filled('to_date')) {
                $query->whereDate('occurred_at', '<=', $request->to_date);
            }

            $activities = $query
                ->orderByDesc('occurred_at')
                ->orderByDesc('id')
                ->paginate($request->get('per_page', 30));

            $activities->getCollection()->transform(function ($activity) {
                return [
                    'id' => $activity->id,
                    'activity_type' => $activity->activity_type,
                    'title' => $activity->title,
                    'description' => $activity->description,
                    'subject_type' => $activity->subject_type,
                    'subject_id' => $activity->subject_id,
                    'pipeline_stage' => $activity->pipelineStage,
                    'from_stage' => $activity->fromStage,
                    'to_stage' => $activity->toStage,
                    'metadata' => $activity->metadata,
                    'actor' => $activity->actor ? [
                        'id' => $activity->actor->id,
                        'name' => trim(($activity->actor->first_name ?? '') . ' ' . ($activity->actor->last_name ?? '')),
                        'email' => $activity->actor->email,
                    ] : null,
                    'occurred_at' => $activity->occurred_at,
                    'occurred_at_display' => $activity->occurred_at?->format('M d, Y h:i A'),
                    'occurred_at_ago' => $activity->occurred_at?->diffForHumans(),
                ];
            });

            return response()->json(data_res(200, 'Candidate activity feed fetched successfully.', [
                'mapping' => [
                    'id' => $mapping->id,
                    'candidate_source' => $mapping->candidate_source,
                    'candidate_id' => $mapping->candidate_id,
                    'external_candidate_id' => $mapping->external_candidate_id,
                    'job_source' => $mapping->job_source,
                    'job_id' => $mapping->job_id,
                    'external_job_id' => $mapping->external_job_id,
                    'pipeline_id' => $mapping->pipeline_id,
                    'current_pipeline_stage_id' => $mapping->pipeline_stage_id,
                ],
                'activities' => $activities,
            ]), 200);
        } catch (Exception $e) {
            Log::error('Candidate activity feed error: ' . $e->getMessage());

            return response()->json(
                data_res(500, Config::get('api_messages.went_wrong'), null),
                500
            );
        }
    }

   public function addNote(Request $request, $mappingId)
{
    try {
        $validator = Validator::make($request->all(), [
            'note' => 'required|string|max:5000',
        ]);

        if ($validator->fails()) {
            return response()->json(
                data_res(
                    201,
                    Config::get('api_messages.invalid'),
                    $validator->errors()
                ),
                201
            );
        }

        $mapping = $this->authorizedMapping(
            $request,
            $mappingId
        );

        if (! $mapping) {
            return response()->json(
                data_res(
                    404,
                    'Candidate pipeline mapping not found.',
                    null
                ),
                404
            );
        }

        $currentTime = now();

        $activity = CandidateActivityLogger::log(
            $mapping,
            'note_added',
            'Note added',
            $request->note,
            [
                'pipeline_stage_id' =>
                    $mapping->pipeline_stage_id,

                'actor_id' =>
                    $request->user()->id
                    ?? auth()->id(),

                'occurred_at' =>
                    $currentTime,
            ]
        );

        return response()->json(
            data_res(
                200,
                'Note added successfully.',
                $activity->load(
                    'actor',
                    'pipelineStage'
                )
            ),
            200
        );
    } catch (Exception $e) {
        Log::error(
            'Candidate activity note error: ' .
            $e->getMessage(),
            [
                'line' => $e->getLine(),
                'file' => $e->getFile(),
            ]
        );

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

    private function authorizedMapping(Request $request, $mappingId): ?CandidatePipelineMapping
    {
        $organizationId = $request->user()->organization_id ?? 1;

        return CandidatePipelineMapping::with(['pipeline', 'pipelineStage'])
            ->where('id', $mappingId)
            ->whereHas('pipeline', function ($query) use ($organizationId) {
                $query->where('organization_id', $organizationId);
            })
            ->first();
    }
}
