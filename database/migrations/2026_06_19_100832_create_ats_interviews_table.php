<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ats_interviews', function (Blueprint $table) {
            $table->id();

            $table->unsignedBigInteger('candidate_id')->nullable();

            $table->enum('candidate_source', [
                'ats_candidate',
                'workassist_candidate',
            ]);

            $table->unsignedBigInteger('external_candidate_id')->nullable();

            $table->unsignedBigInteger('job_id')->nullable();

            $table->enum('job_source', [
                'ats_jobs_only',
                'ats_posted_workassist_job',
                'workassist_job',
            ])->nullable();

            $table->unsignedBigInteger('external_job_id')->nullable();

            $table->unsignedBigInteger(
                'candidate_pipeline_mapping_id'
            )->nullable();

            $table->unsignedBigInteger('pipeline_id')->nullable();
            $table->unsignedBigInteger('pipeline_stage_id')->nullable();

            $table->string('interview_title')->nullable();
            $table->text('description')->nullable();

            $table->enum('interview_type', [
                'video_call',
                'phone_call',
                'on_site',
                'other',
            ])->default('video_call');

            $table->date('interview_date');
            $table->time('start_time');
            $table->time('end_time')->nullable();

            $table->unsignedInteger(
                'duration_minutes'
            )->default(60);

            $table->string(
                'time_zone',
                100
            )->default('Asia/Kolkata');

            $table->boolean(
                'interviewer_added'
            )->default(false);

            $table->boolean(
                'meeting_link_added'
            )->default(false);

            $table->enum('meeting_link_type', [
                'auto_generate',
                'manual',
            ])->nullable();

            $table->text('meeting_link')->nullable();

            /*
             * Google Calendar / Google Meet fields.
             */
            $table->string(
                'google_calendar_event_id',
                255
            )->nullable();

            $table->string(
                'google_meet_conference_id',
                255
            )->nullable();

            $table->text(
                'google_calendar_event_link'
            )->nullable();

            $table->boolean(
                'location_added'
            )->default(false);

            $table->text('location')->nullable();

            $table->boolean(
                'candidate_calendar_invite'
            )->default(false);

            $table->boolean(
                'interviewer_calendar_invite'
            )->default(false);

            $table->text('candidate_note')->nullable();

            $table->enum('status', [
                'scheduled',
                'in_progress',
                'completed',
                'cancelled',
                'rescheduled',
                'no_show',
            ])->default('scheduled');

            $table->enum('result', [
                'pending',
                'selected',
                'rejected',
                'on_hold',
                'next_round',
            ])->default('pending');

            $table->unsignedBigInteger('decision_by')->nullable();
            $table->timestamp('decision_at')->nullable();
            $table->text('decision_note')->nullable();

            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();

            $table->timestamps();
            $table->softDeletes();

            $table->index(
                ['candidate_id', 'candidate_source'],
                'ats_interviews_candidate_source_index'
            );

            $table->index(
                ['job_id', 'job_source'],
                'ats_interviews_job_source_index'
            );

            $table->index(
                ['pipeline_id', 'pipeline_stage_id'],
                'ats_interviews_pipeline_stage_index'
            );

            $table->index(
                ['interview_date', 'status'],
                'ats_interviews_date_status_index'
            );

            $table->index(
                'candidate_pipeline_mapping_id',
                'ats_interviews_mapping_index'
            );

            $table->index(
                [
                    'candidate_pipeline_mapping_id',
                    'pipeline_stage_id',
                    'status',
                ],
                'ats_interviews_mapping_stage_status_index'
            );

            $table->index(
                'result',
                'ats_interviews_result_index'
            );

            $table->index(
                'google_calendar_event_id',
                'ats_interviews_google_event_index'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ats_interviews');
    }
};
