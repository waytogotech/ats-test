<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ats_work_manage_tasks', function (Blueprint $table) {
            $table->id();

            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('user_id');

            $table->enum('job_source', [
                'ats_jobs_only',
                'ats_posted_workassist_job',
                'workassist_job',
            ]);

            $table->unsignedBigInteger('job_id')->nullable();
            $table->unsignedBigInteger('external_job_id')->nullable();

            $table->date('task_date');

            $table->unsignedBigInteger('created_by');
            $table->unsignedBigInteger('updated_by')->nullable();

            $table->timestamps();

            $table->index([
                'organization_id',
                'user_id',
                'task_date',
            ], 'wm_task_user_date_idx');

            $table->index([
                'organization_id',
                'job_source',
                'job_id',
                'external_job_id',
            ], 'wm_task_job_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ats_work_manage_tasks');
    }
};