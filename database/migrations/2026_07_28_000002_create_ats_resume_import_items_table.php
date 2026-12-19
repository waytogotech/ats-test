<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('ats_resume_import_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('batch_id')->index();
            $table->unsignedBigInteger('organization_id')->index();
            $table->unsignedBigInteger('created_by')->index();
            $table->string('original_file_name');
            $table->string('stored_file_path');
            $table->char('file_hash', 64)->index();
            $table->string('file_type', 20)->nullable();
            $table->unsignedBigInteger('file_size')->default(0);
            $table->string('parse_status', 30)->default('pending')->index();
            $table->string('classification', 30)->default('new')->index();
            $table->json('parsed_data')->nullable();
            $table->unsignedTinyInteger('accuracy_matched')->nullable();
            $table->string('candidate_email')->nullable()->index();
            $table->string('candidate_mobile', 40)->nullable()->index();
            $table->unsignedBigInteger('existing_candidate_id')->nullable()->index();
            $table->unsignedBigInteger('duplicate_item_id')->nullable()->index();
            $table->unsignedBigInteger('saved_candidate_id')->nullable()->index();
            $table->text('error_message')->nullable();
            $table->timestamp('parsed_at')->nullable();
            $table->timestamp('saved_at')->nullable();
            $table->timestamps();

            $table->unique(['batch_id', 'file_hash'], 'ats_resume_import_batch_file_unique');
            $table->foreign('batch_id')->references('id')->on('ats_resume_import_batches')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ats_resume_import_items');
    }
};
