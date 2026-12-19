<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('ats_candidate_resumes', function (Blueprint $table) {
    $table->id();
    $table->foreignId('candidate_id')->constrained('ats_candidates')->cascadeOnDelete();

    $table->string('file_name');
    $table->string('file_path');
    $table->string('file_type')->nullable();
    $table->integer('file_size')->nullable();

    $table->boolean('is_ai_parsed')->default(false);
    $table->string('ai_parse_status')->nullable();
    $table->integer('ai_confidence')->nullable();
    $table->text('ai_summary')->nullable();

    $table->timestamps();
});
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ats_candidate_resumes');
    }
};
