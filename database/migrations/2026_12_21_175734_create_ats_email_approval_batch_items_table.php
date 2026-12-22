<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ats_email_approval_batch_items', function (Blueprint $table) {

            $table->id();

            $table->unsignedBigInteger('batch_id');

            $table->unsignedBigInteger('candidate_pipeline_mapping_id');

            $table->unsignedBigInteger('candidate_id')->nullable();

            $table->string('candidate_source', 50)->default('ats');

            $table->unsignedBigInteger('external_candidate_id')->nullable();

            $table->unsignedBigInteger('cv_approval_id')->nullable();

            $table->unsignedBigInteger('sourced_by')->nullable();

            $table->text('resume_url')->nullable();

            $table->json('tracker_snapshot')->nullable();

            $table->unsignedInteger('approved_count')->default(0);
            $table->unsignedInteger('rejected_count')->default(0);
            $table->unsignedInteger('pending_count')->default(0);

            $table->enum('status', [
                'pending',
                'in_progress',
                'completed',
                'rejected',
                'skipped',
                'expired',
            ])->default('pending');

            $table->unsignedBigInteger('completed_by')->nullable();

            $table->timestamp('completed_at')->nullable();

            $table->text('remarks')->nullable();

            $table->timestamps();

            $table->foreign('batch_id', 'fk_eabi_batch')
                ->references('id')
                ->on('ats_email_approval_batches')
                ->restrictOnDelete();

            $table->unique(
                ['batch_id', 'candidate_pipeline_mapping_id'],
                'uq_eabi_batch_mapping'
            );

            $table->index(
                ['candidate_pipeline_mapping_id', 'status'],
                'idx_eabi_mapping_status'
            );

            $table->index(
                ['candidate_source', 'candidate_id'],
                'idx_eabi_candidate'
            );

            $table->index(
                ['candidate_source', 'external_candidate_id'],
                'idx_eabi_external_candidate'
            );

            $table->index('cv_approval_id');
            $table->index('sourced_by');
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ats_email_approval_batch_items');
    }
};
