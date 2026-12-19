<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('ats_job_merge_groups', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id')->index();
            $table->unsignedBigInteger('requested_by')->index();
            $table->string('status', 20)->default('pending')->index();
            $table->unsignedInteger('required_approvals')->default(0);
            $table->unsignedInteger('approved_approvals')->default(0);
            $table->timestamp('activated_at')->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamp('inactivated_at')->nullable();
            $table->text('request_remarks')->nullable();
            $table->timestamps();
            $table->index(['organization_id', 'status']);
        });

        Schema::create('ats_job_merge_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merge_group_id')->constrained('ats_job_merge_groups')->cascadeOnDelete();
            $table->string('job_source', 40);
            $table->unsignedBigInteger('job_id')->nullable();
            $table->unsignedBigInteger('external_job_id')->nullable();
            $table->string('job_key', 120); // canonical source + ID, resolved before insert
            $table->unsignedBigInteger('owner_ats_user_id')->nullable()->index();
            $table->unsignedBigInteger('owner_external_recruiter_id')->nullable();
            $table->boolean('is_primary')->default(false);
            $table->decimal('match_score', 5, 2)->nullable();
            $table->timestamps();
            $table->unique(['merge_group_id', 'job_key'], 'merge_item_group_job_unique');
            $table->index('job_key');
        });

        Schema::create('ats_job_merge_approvals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merge_group_id')->constrained('ats_job_merge_groups')->cascadeOnDelete();
            $table->unsignedBigInteger('approver_ats_user_id')->nullable()->index();
            $table->unsignedBigInteger('approver_external_recruiter_id')->nullable()->index();
            $table->string('approver_key', 100); // canonical identity, e.g. ats:48 or wa:215
            $table->string('status', 20)->default('pending');
            $table->text('remarks')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
            $table->unique(['merge_group_id', 'approver_key'], 'merge_approval_group_approver_unique');
        });

        Schema::create('ats_job_merge_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merge_group_id')->constrained('ats_job_merge_groups')->cascadeOnDelete();
            $table->unsignedBigInteger('actor_ats_user_id')->nullable();
            $table->unsignedBigInteger('actor_external_recruiter_id')->nullable();
            $table->string('action', 60);
            $table->string('old_status', 20)->nullable();
            $table->string('new_status', 20)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['merge_group_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ats_job_merge_events');
        Schema::dropIfExists('ats_job_merge_approvals');
        Schema::dropIfExists('ats_job_merge_items');
        Schema::dropIfExists('ats_job_merge_groups');
    }
};
