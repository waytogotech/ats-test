<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fast_resume_import_batches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id')->index();
            $table->unsignedBigInteger('created_by')->index();
            $table->uuid('batch_uuid')->unique();

            $table->unsignedInteger('expected_files')->default(0);
            $table->unsignedInteger('uploaded_files')->default(0);
            $table->unsignedInteger('processed_files')->default(0);
            $table->unsignedInteger('saved_files')->default(0);
            $table->unsignedInteger('existing_files')->default(0);
            $table->unsignedInteger('skipped_files')->default(0);
            $table->unsignedInteger('failed_files')->default(0);

            $table->string('status', 30)->default('uploading')->index();
            $table->timestamp('upload_completed_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->text('failure_message')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fast_resume_import_batches');
    }
};
