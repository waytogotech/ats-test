<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ats_pipeline_stages', function (Blueprint $table) {

            $table->boolean('is_email_approval_stage')
                ->default(false)
                ->after('is_required');

            $table->boolean('requires_email_approval_completion')
                ->default(false)
                ->after('requires_email_approval');
        });
    }

    public function down(): void
    {
        Schema::table('ats_pipeline_stages', function (Blueprint $table) {

            $table->dropColumn([
                'is_email_approval_stage',
                'requires_email_approval_completion',
            ]);
        });
    }
};
