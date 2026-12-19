<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ats_interview_interviewers', function (Blueprint $table) {
            $table->id();

            $table->unsignedBigInteger('interview_id');
            $table->unsignedBigInteger('interviewer_id')->nullable();

            $table->enum('interviewer_type', [
                'internal',
                'external',
            ])->default('internal');

            $table->string('interviewer_name')->nullable();
            $table->string('interviewer_email')->nullable();
            $table->string('phone_country_code', 10)->nullable();
            $table->string('phone_number', 25)->nullable();
            $table->string('company')->nullable();
            $table->string('designation')->nullable();
            $table->string('role_in_interview')->nullable();

            $table->boolean('calendar_invite')->default(false);
            $table->boolean('meeting_link_access')->default(true);
            $table->boolean('resume_access')->default(false);
            $table->boolean('candidate_contact_access')->default(false);
            $table->boolean('feedback_access')->default(true);

            $table->enum('status', [
                'assigned',
                'accepted',
                'declined',
                'completed',
                'cancelled',
            ])->default('assigned');

            $table->timestamps();

            $table->index('interview_id');
            $table->index('interviewer_id');
            $table->index('interviewer_email');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ats_interview_interviewers');
    }
};
