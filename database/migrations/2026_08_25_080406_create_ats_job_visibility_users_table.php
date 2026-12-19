<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(
            'ats_job_visibility_users',
            function (Blueprint $table) {
                $table->id();

                $table->unsignedBigInteger(
                    'job_basic_detail_id'
                );

                $table->unsignedBigInteger(
                    'user_id'
                );

                $table->timestamps();

                $table->foreign(
                    'job_basic_detail_id',
                    'job_visibility_job_fk'
                )
                    ->references('id')
                    ->on('ats_job_basic_details')
                    ->cascadeOnDelete();

                $table->foreign(
                    'user_id',
                    'job_visibility_user_fk'
                )
                    ->references('id')
                    ->on('users')
                    ->cascadeOnDelete();

                $table->unique(
                    [
                        'job_basic_detail_id',
                        'user_id',
                    ],
                    'job_visibility_unique'
                );
            }
        );
    }

    public function down(): void
    {
        Schema::dropIfExists(
            'ats_job_visibility_users'
        );
    }
};
