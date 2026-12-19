<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ats_user_corphive_mappings', function (Blueprint $table) {

            $table->string('lookup_status', 30)
                ->default('pending')
                ->after('corphive_mobile');

            $table->text('lookup_message')
                ->nullable()
                ->after('lookup_status');

            $table->timestamp('last_checked_at')
                ->nullable()
                ->after('lookup_message');
        });

        /*
        |--------------------------------------------------------------------------
        | corphive_user_id must be nullable
        |--------------------------------------------------------------------------
        |
        | Mapped user      => actual Corphive user id
        | Not found        => NULL
        | Conflict         => NULL
        |--------------------------------------------------------------------------
        */

        DB::statement("
            ALTER TABLE ats_user_corphive_mappings
            MODIFY corphive_user_id BIGINT UNSIGNED NULL
        ");
    }

    public function down(): void
    {
        /*
        |--------------------------------------------------------------------------
        | Important:
        | NULL records cannot be converted back to NOT NULL directly.
        |--------------------------------------------------------------------------
        */

        DB::table('ats_user_corphive_mappings')
            ->whereNull('corphive_user_id')
            ->delete();

        DB::statement("
            ALTER TABLE ats_user_corphive_mappings
            MODIFY corphive_user_id BIGINT UNSIGNED NOT NULL
        ");

        Schema::table('ats_user_corphive_mappings', function (Blueprint $table) {
            $table->dropColumn([
                'lookup_status',
                'lookup_message',
                'last_checked_at',
            ]);
        });
    }
};