<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ats_email_approval_recipients', function (Blueprint $table) {
            $table->boolean('mandatory_approval')
                ->default(false)
                ->after('recipient_id');
        });
    }

    public function down(): void
    {
        Schema::table('ats_email_approval_recipients', function (Blueprint $table) {
            $table->dropColumn('mandatory_approval');
        });
    }
};
