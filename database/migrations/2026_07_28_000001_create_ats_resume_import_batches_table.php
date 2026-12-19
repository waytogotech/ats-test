<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('ats_resume_import_batches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id')->index();
            $table->unsignedBigInteger('created_by')->index();
            $table->uuid('batch_uuid')->unique();
            $table->string('status', 30)->default('pending')->index();
            $table->unsignedInteger('total_resumes')->default(0);
            $table->unsignedInteger('processed_resumes')->default(0);
            $table->unsignedInteger('ready_resumes')->default(0);
            $table->unsignedInteger('error_resumes')->default(0);
            $table->unsignedInteger('existing_resumes')->default(0);
            $table->unsignedInteger('duplicate_resumes')->default(0);
            $table->unsignedInteger('skipped_resumes')->default(0);
            $table->unsignedInteger('saved_resumes')->default(0);
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('save_started_at')->nullable();
            $table->timestamp('save_completed_at')->nullable();
            $table->text('failure_message')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ats_resume_import_batches');
    }
};
