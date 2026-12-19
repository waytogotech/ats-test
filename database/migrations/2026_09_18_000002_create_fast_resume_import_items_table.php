<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fast_resume_import_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('batch_id')->index();
            $table->unsignedBigInteger('organization_id')->index();
            $table->unsignedBigInteger('created_by')->index();

            $table->string('original_file_name');
            $table->string('stored_file_path');
            $table->string('file_hash', 64)->index();
            $table->string('file_type', 10)->nullable();
            $table->unsignedBigInteger('file_size')->nullable();

            $table->string('status', 30)->default('uploaded')->index();
            $table->unsignedBigInteger('candidate_id')->nullable()->index();
            $table->text('error_message')->nullable();
            $table->timestamp('processing_started_at')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            $table->unique(
                ['batch_id', 'file_hash'],
                'fast_resume_items_batch_hash_unique'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fast_resume_import_items');
    }
};
