<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ats_company_owners', function (Blueprint $table) {
            $table->id();

            $table->unsignedBigInteger('company_id');

            $table->string('full_name', 255);
            $table->string('email', 255)->nullable();
            $table->string('country_code', 10)->nullable();
            $table->string('mobile_number', 30)->nullable();
            $table->string('designation', 255)->nullable();

            $table->boolean('is_primary')
                ->default(false);

            $table->string('status', 30)
                ->default('active');

            $table->timestamps();

            $table->foreign(
                'company_id',
                'ats_company_owner_company_fk'
            )
                ->references('id')
                ->on('ats_companies')
                ->cascadeOnDelete();

            $table->index(
                ['company_id', 'is_primary'],
                'ats_company_owner_primary_idx'
            );

            $table->index(
                ['company_id', 'status'],
                'ats_company_owner_status_idx'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ats_company_owners');
    }
};
