<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ats_candidate_activities', function (Blueprint $table) {
            $table->id();

            $table
                ->unsignedBigInteger('organization_id')
                ->nullable();

            $table
                ->unsignedBigInteger('candidate_pipeline_mapping_id');

            $table
                ->unsignedBigInteger('candidate_id')
                ->nullable();

            $table
                ->string('candidate_source', 50);

            $table
                ->unsignedBigInteger('external_candidate_id')
                ->nullable();

            $table
                ->unsignedBigInteger('job_id')
                ->nullable();

            $table
                ->string('job_source', 50)
                ->nullable();

            $table
                ->unsignedBigInteger('external_job_id')
                ->nullable();

            $table
                ->unsignedBigInteger('pipeline_id');

            $table
                ->unsignedBigInteger('pipeline_stage_id')
                ->nullable();

            $table
                ->unsignedBigInteger('from_stage_id')
                ->nullable();

            $table
                ->unsignedBigInteger('to_stage_id')
                ->nullable();

            $table
                ->string('activity_type', 100);

            $table
                ->string('title', 255);

            $table
                ->text('description')
                ->nullable();

            $table
                ->string('subject_type', 150)
                ->nullable();

            $table
                ->unsignedBigInteger('subject_id')
                ->nullable();

            $table
                ->json('metadata')
                ->nullable();

            $table
                ->unsignedBigInteger('actor_id')
                ->nullable();

            $table
                ->timestamp('occurred_at')
                ->nullable();

            $table->timestamps();

            $table->index(
                'organization_id',
                'idx_candidate_activities_org'
            );

            $table->index(
                'candidate_pipeline_mapping_id',
                'idx_candidate_activities_mapping'
            );

            $table->index(
                ['candidate_source', 'candidate_id', 'external_candidate_id'],
                'idx_candidate_activities_candidate'
            );

            $table->index(
                ['job_source', 'job_id', 'external_job_id'],
                'idx_candidate_activities_job'
            );

            $table->index(
                ['pipeline_id', 'pipeline_stage_id'],
                'idx_candidate_activities_pipeline_stage'
            );

            $table->index(
                ['from_stage_id', 'to_stage_id'],
                'idx_candidate_activities_stage_change'
            );

            $table->index(
                ['activity_type', 'occurred_at'],
                'idx_candidate_activities_type_date'
            );

            $table->index(
                ['subject_type', 'subject_id'],
                'idx_candidate_activities_subject'
            );

            $table->index(
                'actor_id',
                'idx_candidate_activities_actor'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ats_candidate_activities');
    }
};