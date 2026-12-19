<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ats_user_corphive_mappings', function (Blueprint $table) {
            $table->id();

            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('ats_user_id');

            $table->unsignedBigInteger('corphive_user_id');

            $table->string('corphive_email')->nullable();
            $table->string('corphive_mobile', 50)->nullable();

            $table->boolean('is_active')->default(true);

            $table->timestamps();

            $table->unique(
                ['organization_id', 'ats_user_id'],
                'ats_user_corphive_org_user_unique'
            );

            $table->unique(
                'corphive_user_id',
                'ats_user_corphive_user_unique'
            );

            $table->index(
                ['organization_id', 'is_active'],
                'ats_user_corphive_active_index'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ats_user_corphive_mappings');
    }
};