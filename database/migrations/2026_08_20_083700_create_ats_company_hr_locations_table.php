<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(
            'ats_company_hr_locations',
            function (Blueprint $table) {

                $table->id();

                $table->unsignedBigInteger(
                    'hr_contact_id'
                );

                $table->string(
                    'city',
                    255
                );

                $table->string(
                    'state',
                    255
                );

                $table->unsignedInteger(
                    'sort_order'
                )->default(1);

                $table->timestamps();

                $table->foreign(
                    'hr_contact_id',
                    'ats_company_hr_location_hr_fk'
                )
                    ->references('id')
                    ->on('ats_company_hr_contacts')
                    ->cascadeOnDelete();

                $table->unique(
                    [
                        'hr_contact_id',
                        'city',
                        'state',
                    ],
                    'ats_company_hr_location_unique'
                );

                $table->index(
                    [
                        'city',
                        'state',
                    ],
                    'ats_company_hr_location_search_idx'
                );
            }
        );
    }

    public function down(): void
    {
        Schema::dropIfExists(
            'ats_company_hr_locations'
        );
    }
};
