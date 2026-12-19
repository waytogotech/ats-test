<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ats_corphive_jobs', function (Blueprint $table) {

            $table->id();

            /*
            |--------------------------------------------------------------------------
            | ATS Ownership
            |--------------------------------------------------------------------------
            */

            $table->unsignedBigInteger('organization_id');

            $table->unsignedBigInteger('ats_user_id');

            /*
            |--------------------------------------------------------------------------
            | Corphive User Mapping
            |--------------------------------------------------------------------------
            */

            $table->unsignedBigInteger('corphive_user_id');

            /*
            |--------------------------------------------------------------------------
            | Corphive Job
            |--------------------------------------------------------------------------
            |
            | Initially NULL.
            | Corphive API create success hone ke baad actual Corphive job id save.
            |--------------------------------------------------------------------------
            */

            $table->unsignedBigInteger('corphive_job_id')
                ->nullable();

            /*
            |--------------------------------------------------------------------------
            | Basic Display Data
            |--------------------------------------------------------------------------
            |
            | Full Corphive job ATS table me duplicate nahi karenge.
            | Sirf listing/approval ke liye basic data.
            |--------------------------------------------------------------------------
            */

            $table->string('job_title')
                ->nullable();

            /*
            |--------------------------------------------------------------------------
            | Corphive Status
            |--------------------------------------------------------------------------
            |
            | 0 = inactive/pending
            | 1 = active/live
            |--------------------------------------------------------------------------
            */

            $table->tinyInteger('corphive_status')
                ->default(0);

            /*
            |--------------------------------------------------------------------------
            | ATS Corphive Approval
            |--------------------------------------------------------------------------
            |
            | pending
            | approved
            | rejected
            |--------------------------------------------------------------------------
            */

            $table->string('approval_status', 30)
                ->default('pending');

            $table->unsignedBigInteger('approved_by')
                ->nullable();

            $table->timestamp('approved_at')
                ->nullable();

            $table->unsignedBigInteger('rejected_by')
                ->nullable();

            $table->timestamp('rejected_at')
                ->nullable();

            $table->text('rejection_reason')
                ->nullable();

            /*
            |--------------------------------------------------------------------------
            | Sync State
            |--------------------------------------------------------------------------
            |
            | pending
            | synced
            | failed
            |--------------------------------------------------------------------------
            */

            $table->string('sync_status', 30)
                ->default('pending');

            $table->text('last_sync_error')
                ->nullable();

            $table->timestamp('last_synced_at')
                ->nullable();

            /*
            |--------------------------------------------------------------------------
            | Request Snapshot
            |--------------------------------------------------------------------------
            |
            | Future debugging / approval comparison ke liye.
            | Corphive ki complete structure ko ATS relational tables me
            | duplicate nahi karna padega.
            |--------------------------------------------------------------------------
            */

            $table->json('job_payload')
                ->nullable();

            $table->timestamps();

            /*
            |--------------------------------------------------------------------------
            | Indexes
            |--------------------------------------------------------------------------
            */

            $table->unique(
                'corphive_job_id',
                'ats_corphive_jobs_corphive_job_unique'
            );

            $table->index(
                [
                    'organization_id',
                    'ats_user_id',
                ],
                'ats_corphive_jobs_org_user_index'
            );

            $table->index(
                [
                    'organization_id',
                    'approval_status',
                ],
                'ats_corphive_jobs_approval_index'
            );

            $table->index(
                'corphive_user_id',
                'ats_corphive_jobs_corphive_user_index'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(
            'ats_corphive_jobs'
        );
    }
};