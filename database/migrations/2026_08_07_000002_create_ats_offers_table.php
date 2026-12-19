<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ats_offers', function (Blueprint $table) {
            $table->id();

            /*
            |--------------------------------------------------------------------------
            | Organization and pipeline mapping
            |--------------------------------------------------------------------------
            */

            $table->unsignedBigInteger('organization_id');

            $table->unsignedBigInteger(
                'candidate_pipeline_mapping_id'
            );

            /*
            |--------------------------------------------------------------------------
            | Candidate identity
            |--------------------------------------------------------------------------
            */

            $table
                ->unsignedBigInteger('candidate_id')
                ->nullable();

            $table->enum('candidate_source', [
                'ats_candidate',
                'workassist_candidate',
            ]);

            $table
                ->unsignedBigInteger('external_candidate_id')
                ->nullable();

            /*
            |--------------------------------------------------------------------------
            | Job identity
            |--------------------------------------------------------------------------
            */

            $table
                ->unsignedBigInteger('job_id')
                ->nullable();

            $table->enum('job_source', [
                'ats_jobs_only',
                'ats_posted_workassist_job',
                'workassist_job',
            ]);

            $table
                ->unsignedBigInteger('external_job_id')
                ->nullable();

            /*
            |--------------------------------------------------------------------------
            | Pipeline
            |--------------------------------------------------------------------------
            */

            $table->unsignedBigInteger('pipeline_id');

            $table
                ->unsignedBigInteger('pipeline_stage_id')
                ->nullable();

            /*
            |--------------------------------------------------------------------------
            | Offer identity
            |--------------------------------------------------------------------------
            */

            $table->string('offer_number', 50);

            $table
                ->string('offer_title', 255)
                ->nullable();

            /*
            |--------------------------------------------------------------------------
            | Wizard progress
            |--------------------------------------------------------------------------
            |
            | 1 = Offer Details
            | 2 = Compensation
            | 3 = Offer Letter
            | 4 = Review and Send
            |
            */

            $table
                ->unsignedTinyInteger('wizard_step')
                ->default(1);

            $table
                ->boolean('offer_details_completed')
                ->default(false);

            $table
                ->boolean('compensation_completed')
                ->default(false);

            $table
                ->boolean('offer_letter_completed')
                ->default(false);

            $table
                ->boolean('review_completed')
                ->default(false);

            /*
            |--------------------------------------------------------------------------
            | Offer details
            |--------------------------------------------------------------------------
            */

            $table
                ->unsignedBigInteger('offer_template_id')
                ->nullable();

            $table->enum('offer_type', [
                'full_time',
                'part_time',
                'contract',
                'internship',
                'consultant',
                'temporary',
                'other',
            ])->default('full_time');

            $table
                ->date('offer_date')
                ->nullable();

            $table
                ->date('employment_start_date')
                ->nullable();

            $table
                ->date('offer_expiry_date')
                ->nullable();

            $table
                ->string('work_location', 500)
                ->nullable();

            $table
                ->string('department', 255)
                ->nullable();

            $table
                ->unsignedBigInteger('reporting_manager_id')
                ->nullable();

            $table
                ->string('reporting_manager_name', 255)
                ->nullable();

            $table
                ->unsignedInteger('current_notice_period_days')
                ->nullable();

            $table
                ->unsignedInteger('offered_notice_period_days')
                ->nullable();

            /*
            |--------------------------------------------------------------------------
            | Compensation summary
            |--------------------------------------------------------------------------
            */

            $table
                ->string('currency', 10)
                ->default('INR');

            $table
                ->decimal('annual_ctc', 15, 2)
                ->nullable();

            $table
                ->decimal('monthly_ctc', 15, 2)
                ->nullable();

            $table->enum('payment_frequency', [
                'monthly',
                'weekly',
                'bi_weekly',
                'quarterly',
                'annual',
                'other',
            ])->default('monthly');

            /*
            |--------------------------------------------------------------------------
            | Instructions and notes
            |--------------------------------------------------------------------------
            */

            $table
                ->text('special_instructions')
                ->nullable();

            $table
                ->text('internal_notes')
                ->nullable();

            /*
            |--------------------------------------------------------------------------
            | Offer letter
            |--------------------------------------------------------------------------
            */

            $table
                ->unsignedBigInteger('offer_letter_template_id')
                ->nullable();

            $table
                ->longText('offer_letter_content')
                ->nullable();

            /*
            |--------------------------------------------------------------------------
            | Review and send
            |--------------------------------------------------------------------------
            */

            $table->enum('send_mode', [
                'email_to_candidate',
                'share_offer_link',
                'download_offer',
            ])->nullable();

            $table
                ->string('email_to', 255)
                ->nullable();

            $table
                ->string('email_subject', 255)
                ->nullable();

            $table
                ->text('email_message')
                ->nullable();

            $table
                ->string('share_token', 100)
                ->nullable();

            /*
            |--------------------------------------------------------------------------
            | Offer status
            |--------------------------------------------------------------------------
            */

            $table->enum('status', [
                'draft',
                'under_review',
                'approved',
                'sent',
                'accepted',
                'declined',
                'withdrawn',
                'expired',
            ])->default('draft');

            /*
            |--------------------------------------------------------------------------
            | Status and response tracking
            |--------------------------------------------------------------------------
            */

            $table
                ->timestamp('submitted_for_review_at')
                ->nullable();

            $table
                ->timestamp('approved_at')
                ->nullable();

            $table
                ->timestamp('sent_at')
                ->nullable();

            $table
                ->timestamp('viewed_at')
                ->nullable();

            $table
                ->timestamp('responded_at')
                ->nullable();

            $table
                ->timestamp('accepted_at')
                ->nullable();

            $table
                ->timestamp('declined_at')
                ->nullable();

            $table
                ->timestamp('withdrawn_at')
                ->nullable();

            $table
                ->timestamp('expired_at')
                ->nullable();

            $table
                ->text('candidate_response_note')
                ->nullable();

            $table
                ->text('withdrawal_reason')
                ->nullable();

            /*
            |--------------------------------------------------------------------------
            | Ownership and audit
            |--------------------------------------------------------------------------
            */

            $table
                ->unsignedBigInteger('offer_owner_id')
                ->nullable();

            $table
                ->unsignedBigInteger('created_by')
                ->nullable();

            $table
                ->unsignedBigInteger('updated_by')
                ->nullable();

            $table->timestamps();
            $table->softDeletes();

            /*
            |--------------------------------------------------------------------------
            | Unique constraints
            |--------------------------------------------------------------------------
            */

            $table->unique(
                [
                    'organization_id',
                    'offer_number',
                ],
                'ats_offers_org_offer_number_unique'
            );

            $table->unique(
                'share_token',
                'ats_offers_share_token_unique'
            );

            /*
            |--------------------------------------------------------------------------
            | Indexes
            |--------------------------------------------------------------------------
            */

            $table->index(
                'candidate_pipeline_mapping_id',
                'ats_offers_candidate_mapping_index'
            );

            $table->index(
                [
                    'organization_id',
                    'status',
                ],
                'ats_offers_org_status_index'
            );

            $table->index(
                [
                    'candidate_source',
                    'candidate_id',
                    'external_candidate_id',
                ],
                'ats_offers_candidate_identity_index'
            );

            $table->index(
                [
                    'job_source',
                    'job_id',
                    'external_job_id',
                ],
                'ats_offers_job_identity_index'
            );

            $table->index(
                [
                    'pipeline_id',
                    'pipeline_stage_id',
                ],
                'ats_offers_pipeline_stage_index'
            );

            $table->index(
                [
                    'offer_date',
                    'offer_expiry_date',
                ],
                'ats_offers_date_index'
            );

            $table->index(
                'offer_owner_id',
                'ats_offers_owner_index'
            );

            $table->index(
                'offer_letter_template_id',
                'ats_offers_letter_template_index'
            );

            $table->index(
                'send_mode',
                'ats_offers_send_mode_index'
            );

            /*
            |--------------------------------------------------------------------------
            | Foreign keys
            |--------------------------------------------------------------------------
            */

            $table
                ->foreign('candidate_pipeline_mapping_id')
                ->references('id')
                ->on('ats_candidate_pipeline_mappings')
                ->cascadeOnUpdate()
                ->restrictOnDelete();

            $table
                ->foreign('pipeline_id')
                ->references('id')
                ->on('ats_pipelines')
                ->cascadeOnUpdate()
                ->restrictOnDelete();

            $table
                ->foreign('pipeline_stage_id')
                ->references('id')
                ->on('ats_pipeline_stages')
                ->cascadeOnUpdate()
                ->nullOnDelete();

            $table
                ->foreign('offer_letter_template_id')
                ->references('id')
                ->on('ats_offer_letter_templates')
                ->cascadeOnUpdate()
                ->nullOnDelete();

            $table
                ->foreign('reporting_manager_id')
                ->references('id')
                ->on('users')
                ->cascadeOnUpdate()
                ->nullOnDelete();

            $table
                ->foreign('offer_owner_id')
                ->references('id')
                ->on('users')
                ->cascadeOnUpdate()
                ->nullOnDelete();

            $table
                ->foreign('created_by')
                ->references('id')
                ->on('users')
                ->cascadeOnUpdate()
                ->nullOnDelete();

            $table
                ->foreign('updated_by')
                ->references('id')
                ->on('users')
                ->cascadeOnUpdate()
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ats_offers');
    }
};
