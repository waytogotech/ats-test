<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ats_job_pipeline_mappings', function (Blueprint $table) {
            $table->id();

            $table->unsignedBigInteger('organization_id')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->string('job_source', 50)->default('ats');
            $table->unsignedBigInteger('job_id')->nullable();
            $table->unsignedBigInteger('external_job_id')->nullable();
            $table->unsignedBigInteger('pipeline_id');
            $table->enum('status', ['active', 'inactive'])->default('active');

            $table->timestamps();

            $table->foreign('job_id', 'fk_jpm_job')
                ->references('id')
                ->on('ats_job_basic_details')
                ->nullOnDelete();

            $table->foreign('pipeline_id', 'fk_jpm_pipeline')
                ->references('id')
                ->on('ats_pipelines')
                ->cascadeOnDelete();

            $table->index('organization_id', 'idx_jpm_org');
            $table->index('created_by', 'idx_jpm_created_by');
            $table->index('job_source', 'idx_jpm_job_source');
            $table->index('job_id', 'idx_jpm_job_id');
            $table->index('external_job_id', 'idx_jpm_external_job');
            $table->index('pipeline_id', 'idx_jpm_pipeline');
            $table->index('status', 'idx_jpm_status');

            $table->unique(
                ['job_source', 'job_id', 'external_job_id'],
                'uq_jpm_job_identity'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ats_job_pipeline_mappings');
    }
};
