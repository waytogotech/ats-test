<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(
            'ats_company_hr_contacts',
            function (Blueprint $table) {

                $table->id();

                $table->unsignedBigInteger(
                    'company_id'
                );

                $table->string(
                    'full_name',
                    255
                );

                $table->string(
                    'work_email',
                    255
                )->unique();

                $table->string(
                    'designation',
                    255
                );

                $table->string(
                    'profile_photo_path',
                    1000
                )->nullable();

                $table->string(
                    'status',
                    30
                )->default('active');

                $table->boolean(
                    'is_primary'
                )->default(false);

                $table->boolean(
                    'hiring_updates'
                )->default(true);

                $table->boolean(
                    'interview_coordination'
                )->default(true);

                $table->boolean(
                    'offer_communication'
                )->default(true);

                $table->text('comment')
                    ->nullable();

                $table->unsignedBigInteger(
                    'created_by'
                );

                $table->unsignedBigInteger(
                    'updated_by'
                )->nullable();

                $table->timestamps();

                $table->foreign(
                    'company_id',
                    'ats_company_hr_company_fk'
                )
                    ->references('id')
                    ->on('ats_companies')
                    ->cascadeOnDelete();

                $table->foreign(
                    'created_by',
                    'ats_company_hr_created_by_fk'
                )
                    ->references('id')
                    ->on('users')
                    ->restrictOnDelete();

                $table->foreign(
                    'updated_by',
                    'ats_company_hr_updated_by_fk'
                )
                    ->references('id')
                    ->on('users')
                    ->nullOnDelete();

                $table->index(
                    [
                        'company_id',
                        'status',
                    ],
                    'ats_company_hr_company_status_idx'
                );

                $table->index(
                    [
                        'company_id',
                        'is_primary',
                    ],
                    'ats_company_hr_primary_idx'
                );
            }
        );
    }

    public function down(): void
    {
        Schema::dropIfExists(
            'ats_company_hr_contacts'
        );
    }
};
