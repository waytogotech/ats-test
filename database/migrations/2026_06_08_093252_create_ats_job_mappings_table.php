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
        Schema::create('ats_job_mappings', function (Blueprint $table) {
    $table->id();

    $table->foreignId('organization_id')
        ->constrained('ats_master_organizations')
        ->cascadeOnDelete();

    $table->foreignId('ats_job_id')
        ->constrained('ats_job_basic_details')
        ->cascadeOnDelete();

    $table->unsignedBigInteger('external_job_id')->nullable();

    $table->string('external_platform')->default('workassist');

    $table->foreignId('published_by')
        ->constrained('users')
        ->cascadeOnDelete();

    $table->unsignedBigInteger('external_recruiter_id')->nullable();

    $table->string('sync_status')->default('pending');
    // pending, published, failed

    $table->text('sync_error')->nullable();

    $table->timestamp('published_at')->nullable();

    $table->timestamps();

    $table->unique(['ats_job_id', 'external_platform']);
});
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ats_job_mappings');
    }
};
