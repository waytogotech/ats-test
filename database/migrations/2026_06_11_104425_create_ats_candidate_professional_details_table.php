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
       Schema::create('ats_candidate_professional_details', function (Blueprint $table) {
    $table->id();

    $table->foreignId('candidate_id')->constrained('ats_candidates')->cascadeOnDelete();

    $table->string('current_job_title')->nullable();
    $table->string('current_company')->nullable();

    $table->decimal('total_experience', 5, 2)->nullable();
    $table->decimal('relevant_experience', 5, 2)->nullable();

    $table->string('highest_education')->nullable();

    $table->decimal('expected_ctc', 10, 2)->nullable();
    $table->string('expected_ctc_currency')->default('INR');
    $table->string('expected_ctc_unit')->default('LPA');

    $table->string('preferred_location')->nullable();

    $table->timestamps();
});
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ats_candidate_professional_details');
    }
};
