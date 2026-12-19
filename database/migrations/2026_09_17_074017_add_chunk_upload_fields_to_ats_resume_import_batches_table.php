<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ats_resume_import_batches', function (Blueprint $table) {
            $table
                ->unsignedInteger('expected_resumes')
                ->nullable()
                ->after('total_resumes');

            $table
                ->timestamp('upload_completed_at')
                ->nullable()
                ->after('completed_at');
        });
    }

    public function down(): void
    {
        Schema::table('ats_resume_import_batches', function (Blueprint $table) {
            $table->dropColumn([
                'expected_resumes',
                'upload_completed_at',
            ]);
        });
    }
};