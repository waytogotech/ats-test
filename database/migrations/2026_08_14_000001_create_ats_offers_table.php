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

            $table->unsignedBigInteger('candidate_pipeline_mapping_id');
            $table->unsignedBigInteger('created_by');

            $table->string('legal_entity', 255)->nullable();
            $table->string('employment_type', 50);
            $table->string('work_location', 500);
            $table->string('work_model', 50)->nullable();
            $table->date('employment_start_date');
            $table->string('probation_period', 100)->nullable();
            $table->unsignedInteger('notice_period_days')->nullable();
            $table->date('offer_expiry_date');

            $table->string('reporting_manager_name', 255)->nullable();
            $table->string('cost_center', 255)->nullable();
            $table->string('department', 255)->nullable();

            $table->string('currency', 10)->default('INR');
            $table->decimal('annual_ctc', 15, 2);
            $table->decimal('monthly_ctc', 15, 2);
            $table->string('payment_frequency', 50)->default('monthly');

            $table->unsignedBigInteger('offer_letter_template_id')->nullable();

            $table->string('send_mode', 50)->nullable();
            $table->string('email_to', 255)->nullable();
            $table->string('email_subject', 255)->nullable();
            $table->text('email_message')->nullable();

            $table->string('status', 20)->default('draft');
            $table->string('result', 20)->default('pending');

            $table->timestamps();

            $table->foreign('created_by', 'ats_offers_created_by_fk')
                ->references('id')
                ->on('users')
                ->restrictOnDelete();

            $table->foreign('candidate_pipeline_mapping_id', 'ats_offers_candidate_mapping_fk')
                ->references('id')
                ->on('ats_candidate_pipeline_mappings')
                ->cascadeOnDelete();

            $table->foreign('offer_letter_template_id', 'ats_offers_template_fk')
                ->references('id')
                ->on('ats_offer_letter_templates')
                ->nullOnDelete();

            $table->index('candidate_pipeline_mapping_id', 'ats_offers_mapping_idx');
            $table->index('status', 'ats_offers_status_idx');
            $table->index('result', 'ats_offers_result_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ats_offers');
    }
};
