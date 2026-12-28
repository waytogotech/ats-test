<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ats_email_prefill_request_items', function (Blueprint $table) {

            $table->id();

            $table->unsignedBigInteger('request_id');

            $table->unsignedBigInteger('candidate_pipeline_mapping_id');

            $table->unsignedBigInteger('sourced_by');

            $table->json('manual_values')->nullable();

            $table->json('initial_missing_fields')->nullable();

            $table->boolean('initial_resume_missing')->default(false);

            $table->timestamp('requested_at')->nullable();

            $table->unsignedBigInteger('updated_by')->nullable();

            $table->timestamps();

            // Prevent duplicate CVs within the same request.
            $table->unique(
                ['request_id', 'candidate_pipeline_mapping_id'],
                'aepri_request_mapping_unique'
            );

            // Indexes
            $table->index(
                'candidate_pipeline_mapping_id',
                'aepri_mapping_idx'
            );

            $table->index(
                ['sourced_by', 'request_id'],
                'aepri_recruiter_request_idx'
            );

            // Foreign key
            $table->foreign('request_id', 'aepri_request_fk')
                ->references('id')
                ->on('ats_email_prefill_requests')
                ->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ats_email_prefill_request_items');
    }
};