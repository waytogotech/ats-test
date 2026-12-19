<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ats_candidate_previous_experiences', function (Blueprint $table) {

            $table->id();

            $table->unsignedBigInteger('candidate_id');

            $table->string('company_name', 255);

            $table->string('job_title', 255);

            $table->decimal('experience', 5, 2)->nullable();

            $table->timestamps();

            $table->index(
                'candidate_id',
                'idx_previous_experience_candidate_id'
            );

            $table->foreign(
                'candidate_id',
                'fk_previous_experience_candidate'
            )
                ->references('id')
                ->on('ats_candidates')
                ->onDelete('cascade');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(
            'ats_candidate_previous_experiences'
        );
    }
};