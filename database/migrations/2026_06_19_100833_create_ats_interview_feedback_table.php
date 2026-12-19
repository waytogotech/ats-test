<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ats_interview_feedbacks', function (Blueprint $table) {
            $table->id();

            $table->unsignedBigInteger('interview_id');
            $table->unsignedBigInteger('interview_interviewer_id')->nullable();
            $table->unsignedBigInteger('interviewer_id')->nullable();

            $table->unsignedTinyInteger('rating')->nullable();
            $table->enum('recommendation', [
                'selected',
                'rejected',
                'on_hold',
                'next_round',
            ])->nullable();

            $table->text('feedback')->nullable();
            $table->timestamp('submitted_at')->nullable();

            $table->timestamps();

            $table->index('interview_id');
            $table->index('interview_interviewer_id');
            $table->index('interviewer_id');

            $table->unique(
                ['interview_id', 'interview_interviewer_id'],
                'ats_interview_feedback_unique'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ats_interview_feedbacks');
    }
};
