<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ats_user_recruiter_mappings', function (Blueprint $table) {
            $table->id();

            $table->foreignId('organization_id')
                ->constrained('organizations')
                ->cascadeOnDelete();

            $table->foreignId('ats_user_id')
                ->constrained('users')
                ->cascadeOnDelete();

            $table->unsignedBigInteger('external_recruiter_id')->nullable();

            $table->string('external_platform')->default('workassist');

            $table->string('external_email')->nullable();
            $table->string('external_mobile')->nullable();

            $table->boolean('is_active')->default(true);

            $table->timestamps();

            $table->unique([
                'external_platform',
                'external_recruiter_id'
            ], 'unique_external_recruiter');

            $table->unique([
                'ats_user_id',
                'external_platform'
            ], 'unique_ats_user_platform');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ats_user_recruiter_mappings');
    }
};
