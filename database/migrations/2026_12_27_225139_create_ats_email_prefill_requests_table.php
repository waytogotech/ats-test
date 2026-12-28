<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ats_email_prefill_requests', function (Blueprint $table) {

            $table->id();

            $table->unsignedBigInteger('organization_id');

            $table->unsignedBigInteger('company_id')->nullable();

            $table->unsignedBigInteger('job_id');

            $table->string('job_source', 50);

            $table->unsignedBigInteger('external_job_id')->nullable();

            $table->unsignedBigInteger('pipeline_id');

            $table->unsignedBigInteger('pipeline_stage_id');

            $table->json('selected_fields');

            $table->unsignedBigInteger('requested_by');

            $table->timestamp('requested_at')->nullable();

            $table->string('status', 30)->default('open');

            $table->unsignedBigInteger('email_approval_batch_id')->nullable();

            $table->unsignedBigInteger('submitted_by')->nullable();

            $table->timestamp('submitted_at')->nullable();

            $table->timestamps();

            // Indexes
            $table->index(
                ['organization_id', 'status'],
                'aepr_org_status_idx'
            );

            $table->index(
                ['organization_id', 'job_id', 'pipeline_stage_id', 'status'],
                'aepr_job_stage_status_idx'
            );

            $table->index(
                ['requested_by', 'status'],
                'aepr_requester_status_idx'
            );

            $table->index('company_id', 'aepr_company_idx');

            $table->index('external_job_id', 'aepr_external_job_idx');

            $table->index('pipeline_id', 'aepr_pipeline_idx');

            $table->index('email_approval_batch_id', 'aepr_batch_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ats_email_prefill_requests');
    }
};