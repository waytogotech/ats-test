<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ats_approval_queries', function (Blueprint $table) {

            $table->id();

            $table->unsignedBigInteger('organization_id');

            $table->string('query_number', 50)->unique();

            /*
            |--------------------------------------------------------------------------
            | Approval Reference
            |--------------------------------------------------------------------------
            */

            $table->enum('approval_type', [
                'job',
                'cv',
            ]);

            $table->unsignedBigInteger('approval_id')->nullable();

            /*
            |--------------------------------------------------------------------------
            | Job Reference
            |--------------------------------------------------------------------------
            */

            $table->string('job_source', 50);

            $table->unsignedBigInteger('job_id')->nullable();

            $table->unsignedBigInteger('external_job_id')->nullable();

            /*
            |--------------------------------------------------------------------------
            | Candidate Reference
            |--------------------------------------------------------------------------
            */

            $table->string('candidate_source', 50)->nullable();

            $table->unsignedBigInteger('candidate_id')->nullable();

            $table->unsignedBigInteger('external_candidate_id')->nullable();

            /*
            |--------------------------------------------------------------------------
            | Query Users
            |--------------------------------------------------------------------------
            */

            $table->unsignedBigInteger('requested_by');

            $table->unsignedBigInteger('raised_by');

            $table->json('tagged_user_ids')->nullable();

            /*
            |--------------------------------------------------------------------------
            | Query Details
            |--------------------------------------------------------------------------
            */

            $table->string('subject', 255);

            $table->text('note');

            $table->json('conversation')->nullable();

            $table->enum('status', [
                'Open',
                'In Progress',
                'Closed',
            ])->default('Open');

            /*
            |--------------------------------------------------------------------------
            | Last Reply Details
            |--------------------------------------------------------------------------
            */

            $table->unsignedBigInteger('last_replied_by')->nullable();

            $table->timestamp('last_replied_at')->nullable();

            /*
            |--------------------------------------------------------------------------
            | Query Closing Details
            |--------------------------------------------------------------------------
            */

            $table->unsignedBigInteger('closed_by')->nullable();

            $table->timestamp('closed_at')->nullable();

            $table->text('closing_note')->nullable();

            $table->timestamps();

            /*
            |--------------------------------------------------------------------------
            | Indexes
            |--------------------------------------------------------------------------
            */

            $table->index(
                ['organization_id', 'approval_type', 'status'],
                'aaq_org_type_status_idx'
            );

            $table->index(
                ['organization_id', 'job_source', 'job_id', 'status'],
                'aaq_job_status_idx'
            );

            $table->index(
                ['organization_id', 'job_source', 'external_job_id', 'status'],
                'aaq_external_job_status_idx'
            );

            $table->index(
                ['organization_id', 'approval_type', 'approval_id', 'status'],
                'aaq_approval_status_idx'
            );

            $table->index(
                ['organization_id', 'candidate_source', 'candidate_id'],
                'aaq_candidate_idx'
            );

            $table->index(
                ['organization_id', 'candidate_source', 'external_candidate_id'],
                'aaq_external_candidate_idx'
            );

            $table->index(
                ['organization_id', 'raised_by'],
                'aaq_raised_by_idx'
            );

            $table->index(
                ['organization_id', 'requested_by'],
                'aaq_requested_by_idx'
            );

            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ats_approval_queries');
    }
};