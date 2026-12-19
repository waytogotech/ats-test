<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ats_candidate_cv_approvals', function (Blueprint $table) {
            $table->id();

            $table->unsignedBigInteger('organization_id');

            /*
            |--------------------------------------------------------------------------
            | Candidate
            |--------------------------------------------------------------------------
            */

            $table->string('candidate_source', 50);

            $table->unsignedBigInteger('candidate_id')
                ->nullable();

            $table->unsignedBigInteger('external_candidate_id')
                ->nullable();

            /*
            |--------------------------------------------------------------------------
            | Job
            |--------------------------------------------------------------------------
            */

            $table->string('job_source', 50);

            $table->unsignedBigInteger('job_id');

            $table->unsignedBigInteger('external_job_id')
                ->nullable();

            /*
            |--------------------------------------------------------------------------
            | CV Approval Status
            |--------------------------------------------------------------------------
            |
            | Pending
            | Approved
            | Rejected
            |--------------------------------------------------------------------------
            */

            $table->string('status', 30)
                ->default('Pending');

            /*
            |--------------------------------------------------------------------------
            | Request
            |--------------------------------------------------------------------------
            */

            $table->unsignedBigInteger('requested_by');

            $table->timestamp('requested_at')
                ->nullable();

            /*
            |--------------------------------------------------------------------------
            | Review
            |--------------------------------------------------------------------------
            */

            $table->unsignedBigInteger('reviewed_by')
                ->nullable();

            $table->timestamp('reviewed_at')
                ->nullable();

            $table->text('remarks')
                ->nullable();

            $table->text('rejection_reason')
                ->nullable();

            $table->timestamps();

            /*
            |--------------------------------------------------------------------------
            | Indexes
            |--------------------------------------------------------------------------
            */

            $table->index('organization_id');

            $table->index('candidate_source');
            $table->index('candidate_id');
            $table->index('external_candidate_id');

            $table->index('job_source');
            $table->index('job_id');
            $table->index('external_job_id');

            $table->index('status');
            $table->index('requested_by');
            $table->index('reviewed_by');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(
            'ats_candidate_cv_approvals'
        );
    }
};
