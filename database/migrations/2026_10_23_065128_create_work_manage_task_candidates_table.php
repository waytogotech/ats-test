<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ats_work_manage_task_candidates', function (Blueprint $table) {
            $table->id();

            $table->unsignedBigInteger('work_manage_task_id');

            $table->enum('candidate_source', [
                'ats_candidate',
                'workassist_candidate',
            ]);

            $table->unsignedBigInteger('candidate_id')->nullable();
            $table->unsignedBigInteger('external_candidate_id')->nullable();

            $table->enum('calling_status', [
                'Interested',
                'Follow Up',
                'Not Interested',
                'Scheduled',
                'Called',
                'Call Later',
            ]);

            $table->dateTime('reminder_at')->nullable();

            $table->unsignedBigInteger('cv_approval_id')->nullable();

            $table->text('notes')->nullable();

            $table->unsignedBigInteger('created_by');
            $table->unsignedBigInteger('updated_by')->nullable();

            $table->timestamps();

            $table->foreign('work_manage_task_id', 'wm_candidate_task_fk')
                ->references('id')
                ->on('ats_work_manage_tasks')
                ->cascadeOnDelete();

            $table->foreign('cv_approval_id', 'wm_candidate_cv_fk')
                ->references('id')
                ->on('ats_candidate_cv_approvals')
                ->nullOnDelete();

            $table->index([
                'candidate_source',
                'candidate_id',
            ], 'wm_ats_candidate_idx');

            $table->index([
                'candidate_source',
                'external_candidate_id',
            ], 'wm_wa_candidate_idx');

            $table->index('reminder_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ats_work_manage_task_candidates');
    }
};