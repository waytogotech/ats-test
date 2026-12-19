<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ats_candidate_pipeline_mappings', function (Blueprint $table) {
            $table->id();

            $table->unsignedBigInteger('candidate_id')->nullable();
            $table->string('candidate_source', 50)->default('ats_candidate');
            $table->unsignedBigInteger('external_candidate_id')->nullable();

            $table->unsignedBigInteger('job_id')->nullable();
            $table->string('job_source', 50)->default('ats_jobs_only');
            $table->unsignedBigInteger('external_job_id')->nullable();

            $table->unsignedBigInteger('pipeline_id');
            $table->unsignedBigInteger('pipeline_stage_id');
            $table->string('stage')->nullable();
            $table->enum('status', ['active', 'inactive'])->default('active');
            $table->unsignedBigInteger('created_by')->nullable();

            $table->timestamps();

            $table->foreign('candidate_id', 'fk_cpm_candidate')
                ->references('id')
                ->on('ats_candidates')
                ->nullOnDelete();

            $table->foreign('job_id', 'fk_cpm_job')
                ->references('id')
                ->on('ats_job_basic_details')
                ->nullOnDelete();

            $table->foreign('pipeline_id', 'fk_cpm_pipeline')
                ->references('id')
                ->on('ats_pipelines')
                ->cascadeOnDelete();

            $table->foreign('pipeline_stage_id', 'fk_cpm_stage')
                ->references('id')
                ->on('ats_pipeline_stages')
                ->cascadeOnDelete();

            $table->foreign('created_by', 'fk_cpm_created_by')
                ->references('id')
                ->on('users')
                ->nullOnDelete();

            $table->index(['candidate_source', 'external_candidate_id'], 'idx_cpm_candidate_external');
            $table->index(['job_source', 'external_job_id'], 'idx_cpm_job_external');
            $table->index('pipeline_id', 'idx_cpm_pipeline');
            $table->index('pipeline_stage_id', 'idx_cpm_stage');
            $table->index('created_by', 'idx_cpm_created_by');
            $table->index('status', 'idx_cpm_status');

            $table->unique([
                'candidate_source',
                'external_candidate_id',
                'job_source',
                'external_job_id',
                'pipeline_id',
            ], 'uq_cpm_candidate_job_pipeline');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ats_candidate_pipeline_mappings');
    }
};
