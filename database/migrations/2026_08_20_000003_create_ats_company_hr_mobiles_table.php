<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(
            'ats_company_hr_mobiles',
            function (Blueprint $table) {

                $table->id();

                $table->unsignedBigInteger(
                    'hr_contact_id'
                );

                $table->string(
                    'country_code',
                    10
                );

                $table->string(
                    'mobile_number',
                    30
                );

                $table->boolean(
                    'is_primary'
                )->default(false);

                $table->unsignedInteger(
                    'sort_order'
                )->default(1);

                $table->timestamps();

                $table->foreign(
                    'hr_contact_id',
                    'ats_company_hr_mobile_hr_fk'
                )
                    ->references('id')
                    ->on('ats_company_hr_contacts')
                    ->cascadeOnDelete();

                $table->unique(
                    [
                        'country_code',
                        'mobile_number',
                    ],
                    'ats_company_hr_mobile_unique'
                );

                $table->index(
                    'hr_contact_id',
                    'ats_company_hr_mobile_hr_idx'
                );
            }
        );
    }

    public function down(): void
    {
        Schema::dropIfExists(
            'ats_company_hr_mobiles'
        );
    }
};
