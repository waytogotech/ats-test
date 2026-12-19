<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ats_work_manage_task_candidates', function (Blueprint $table) {
            $table->unsignedBigInteger('organization_id')->nullable();
            $table->string('job_key', 100)->nullable();
            $table->string('candidate_key', 100)->nullable();
        });

        DB::statement("
            UPDATE ats_work_manage_task_candidates AS c
            INNER JOIN ats_work_manage_tasks AS t
                ON t.id = c.work_manage_task_id
            SET
                c.organization_id = t.organization_id,
                c.job_key = CASE
                    WHEN t.job_source = 'workassist_job'
                        THEN CONCAT('wa:', t.external_job_id)
                    WHEN t.job_source = 'ats_posted_workassist_job'
                         AND t.external_job_id IS NOT NULL
                        THEN CONCAT('wa:', t.external_job_id)
                    ELSE CONCAT('ats:', t.job_id)
                END,
                c.candidate_key = CASE
                    WHEN c.candidate_source = 'workassist_candidate'
                        THEN CONCAT('wa:', c.external_candidate_id)
                    ELSE CONCAT('ats:', c.candidate_id)
                END
        ");

        // Check and resolve existing duplicates before adding this index.
        Schema::table('ats_work_manage_task_candidates', function (Blueprint $table) {
            $table->unique(
                ['organization_id', 'job_key', 'candidate_key'],
                'wm_unique_job_candidate'
            );
        });
    }

    public function down(): void
    {
        Schema::table('ats_work_manage_task_candidates', function (Blueprint $table) {
            $table->dropUnique('wm_unique_job_candidate');
            $table->dropColumn([
                'organization_id',
                'job_key',
                'candidate_key',
            ]);
        });
    }
};