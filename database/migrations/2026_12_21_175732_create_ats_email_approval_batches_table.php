<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ats_email_approval_batches', function (Blueprint $table) {

            $table->id();

            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('company_id');

            $table->unsignedBigInteger('job_id')->nullable();
            $table->string('job_source', 50)->default('ats');
            $table->unsignedBigInteger('external_job_id')->nullable();

            $table->unsignedBigInteger('pipeline_id');
            $table->unsignedBigInteger('pipeline_stage_id');

            $table->unsignedInteger('required_approval_count')->default(1);
            $table->unsignedSmallInteger('validity_days')->default(7);

            $table->text('approval_condition_note')->nullable();

            $table->string('email_subject')->nullable();
            $table->longText('email_message')->nullable();

            $table->json('selected_fields')->nullable();

            $table->enum('status', [
                'pending',
                'in_progress',
                'completed',
                'expired',
                'skipped',
            ])->default('pending');

            $table->unsignedBigInteger('created_by');

            $table->timestamp('sent_at')->nullable();
            $table->timestamp('completed_at')->nullable();

            $table->timestamps();

            $table->index(
                ['organization_id', 'company_id', 'status'],
                'idx_eab_org_company_status'
            );

            $table->index(
                ['job_source', 'job_id'],
                'idx_eab_job'
            );

            $table->index('external_job_id');
            $table->index('pipeline_id');
            $table->index('pipeline_stage_id');
            $table->index('created_by');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ats_email_approval_batches');
    }
};
