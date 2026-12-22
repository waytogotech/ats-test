<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ats_interviews', function (Blueprint $table) {
            $table->text('preparation_instructions')->nullable()->after('candidate_note');
            $table->string('preparation_attachment', 500)->nullable()->after('preparation_instructions');
        });
    }

    public function down(): void
    {
        Schema::table('ats_interviews', function (Blueprint $table) {
            $table->dropColumn([
                'preparation_instructions',
                'preparation_attachment',
            ]);
        });
    }
};
