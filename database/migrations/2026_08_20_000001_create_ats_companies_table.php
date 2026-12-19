<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ats_companies', function (Blueprint $table) {
            $table->id();

            $table->string('company_code', 30)
                ->nullable()
                ->unique();

            $table->string('company_name', 255)
                ->unique();

            $table->string('legal_name', 255)
                ->nullable();

            $table->string('industry', 255);

            $table->string('website', 500)
                ->nullable();

            $table->text('address')
                ->nullable();

            $table->string('company_logo_path', 1000)
                ->nullable();

            $table->string('status', 30)
                ->default('active');

            $table->unsignedBigInteger('created_by');

            $table->unsignedBigInteger('updated_by')
                ->nullable();

            $table->timestamps();

            $table->foreign(
                'created_by',
                'ats_companies_created_by_fk'
            )
                ->references('id')
                ->on('users')
                ->restrictOnDelete();

            $table->foreign(
                'updated_by',
                'ats_companies_updated_by_fk'
            )
                ->references('id')
                ->on('users')
                ->nullOnDelete();

            $table->index(
                'status',
                'ats_companies_status_idx'
            );

            $table->index(
                'industry',
                'ats_companies_industry_idx'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ats_companies');
    }
};
