<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(
            'ats_candidate_job_trackers',
            function (Blueprint $table) {

                $table->id();

                // Organization and company.
                $table->unsignedBigInteger('organization_id');

                $table->unsignedBigInteger('company_id');

                // Job details.
                $table->string('job_source', 40);

                $table->unsignedBigInteger('job_id');

                $table->unsignedBigInteger('external_job_id')
                    ->nullable();

                // Candidate details.
                $table->string('candidate_source', 40);

                $table->unsignedBigInteger('candidate_id')
                    ->nullable();

                $table->unsignedBigInteger('external_candidate_id')
                    ->nullable();

                $table->string('candidate_key', 50);

                // Tracker data.
                $table->json('tracker_values')
                    ->nullable();

                $table->json('manual_values')
                    ->nullable();

                // Audit details.
                $table->unsignedBigInteger('created_by');

                $table->unsignedBigInteger('updated_by')
                    ->nullable();

                $table->timestamps();

                // One tracker per organization, job and candidate.
                $table->unique(
                    [
                        'organization_id',
                        'job_id',
                        'candidate_key',
                    ],
                    'uq_candidate_job_tracker'
                );

                $table->index(
                    'company_id',
                    'idx_job_tracker_company'
                );

                $table->index(
                    [
                        'organization_id',
                        'candidate_id',
                    ],
                    'idx_job_tracker_candidate'
                );

                $table->index(
                    [
                        'organization_id',
                        'external_candidate_id',
                    ],
                    'idx_job_tracker_external_candidate'
                );
            }
        );
    }

    public function down(): void
    {
        Schema::dropIfExists(
            'ats_candidate_job_trackers'
        );
    }
};