<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ats_job_company_details', function (Blueprint $table) {
            $table->id();

            $table->unsignedBigInteger('job_basic_detail_id');

            $table->unsignedBigInteger('company_id');

            /*
             * Primary Recruiter (Company HR)
             */
            $table->unsignedBigInteger('primary_hr_contact_id');

            /*
             * External Recruiter (Company HR)
             */
            $table->unsignedBigInteger('external_hr_contact_id');

            /*
             * Job Visibility
             *
             * all:
             * All ATS internal users/recruiters of organization.
             *
             * selected:
             * Only users stored in ats_job_visibility_users.
             */
            $table->enum(
                'visibility_type',
                [
                    'all',
                    'selected',
                ]
            )->default('all');

            $table->timestamps();

            $table->foreign(
                'job_basic_detail_id',
                'job_company_detail_job_fk'
            )
                ->references('id')
                ->on('ats_job_basic_details')
                ->cascadeOnDelete();

            $table->foreign(
                'company_id',
                'job_company_detail_company_fk'
            )
                ->references('id')
                ->on('ats_companies')
                ->cascadeOnDelete();

            $table->foreign(
                'primary_hr_contact_id',
                'job_company_detail_primary_hr_fk'
            )
                ->references('id')
                ->on('ats_company_hr_contacts')
                ->restrictOnDelete();

            $table->foreign(
                'external_hr_contact_id',
                'job_company_detail_external_hr_fk'
            )
                ->references('id')
                ->on('ats_company_hr_contacts')
                ->restrictOnDelete();

            $table->unique(
                'job_basic_detail_id',
                'job_company_detail_job_unique'
            );

            $table->index(
                'company_id',
                'job_company_detail_company_idx'
            );

            $table->index(
                'visibility_type',
                'job_company_detail_visibility_idx'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(
            'ats_job_company_details'
        );
    }
};
