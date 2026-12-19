<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn(
            'ats_email_approvals',
            'approval_condition_note'
        )) {
            Schema::table('ats_email_approvals', function (Blueprint $table) {
                $table->text('approval_condition_note')
                    ->nullable()
                    ->after('required_approval_count');
            });
        }

        Schema::table('ats_email_approvals', function (Blueprint $table) {
            $table->unsignedSmallInteger('validity_days')
                ->default(7)
                ->after('approval_condition_note');
        });
    }

    public function down(): void
    {
        Schema::table('ats_email_approvals', function (Blueprint $table) {
            $table->dropColumn('validity_days');
        });
    }
};
