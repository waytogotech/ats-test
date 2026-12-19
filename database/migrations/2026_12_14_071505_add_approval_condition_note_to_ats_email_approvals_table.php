<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ats_email_approvals', function (Blueprint $table) {
            $table->text('approval_condition_note')
                ->nullable()
                ->after('required_approval_count');
        });
    }

    public function down(): void
    {
        Schema::table('ats_email_approvals', function (Blueprint $table) {
            $table->dropColumn('approval_condition_note');
        });
    }
};