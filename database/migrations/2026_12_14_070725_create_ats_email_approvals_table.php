<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ats_email_approvals', function (Blueprint $table) {

            $table->id();

            $table->unsignedBigInteger('organization_id');

            $table->unsignedBigInteger('candidate_pipeline_mapping_id');

            $table->unsignedBigInteger('pipeline_id');

            $table->unsignedBigInteger('pipeline_stage_id');

            $table->unsignedInteger('required_approval_count')
                ->default(0);

            $table->string('email_subject')->nullable();

            $table->longText('email_message')->nullable();

            $table->enum('status', [
                'pending',
                'in_progress',
                'completed',
                'rejected',
                'skipped',
            ])->default('pending');

            $table->unsignedBigInteger('created_by');

            $table->unsignedBigInteger('completed_by')->nullable();

            $table->timestamp('completed_at')->nullable();

            $table->text('remarks')->nullable();

            $table->timestamps();

            $table->unique(
                [
                    'candidate_pipeline_mapping_id',
                    'pipeline_stage_id',
                ],
                'uq_email_approval_mapping_stage'
            );

            $table->index('organization_id');
            $table->index('pipeline_id');
            $table->index('pipeline_stage_id');
            $table->index('status');
            $table->index('created_by');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ats_email_approvals');
    }
};
