<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ats_corphive_user_sync_states', function (Blueprint $table) {
            $table->id();

            $table->unsignedBigInteger('organization_id');

            $table->unsignedBigInteger('last_processed_user_id')
                ->default(0);

            $table->timestamps();

            $table->unique(
                'organization_id',
                'ats_corphive_user_sync_org_unique'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(
            'ats_corphive_user_sync_states'
        );
    }
};