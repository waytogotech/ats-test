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
       Schema::create('ats_candidate_tags', function (Blueprint $table) {
    $table->id();
    $table->foreignId('candidate_id')->constrained('ats_candidates')->cascadeOnDelete();
    $table->string('tag_name');
    $table->timestamps();
});
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ats_candidate_tags');
    }
};
