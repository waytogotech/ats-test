<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ats_email_approval_batches', function (Blueprint $table) {
            $table->json('job_snapshot')
                ->nullable()
                ->after('selected_fields');
        });
    }

    public function down(): void
    {
        Schema::table('ats_email_approval_batches', function (Blueprint $table) {
            $table->dropColumn('job_snapshot');
        });
    }
};