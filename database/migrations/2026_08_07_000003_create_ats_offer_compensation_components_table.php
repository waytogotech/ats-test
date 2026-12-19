<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ats_offer_compensation_components', function (Blueprint $table) {
            $table->id();

            $table->unsignedBigInteger('offer_id');

            $table->string('component_name', 255);
            $table->string('component_code', 100)->nullable();

            $table->enum('component_type', [
                'earning',
                'deduction',
                'employer_contribution',
                'other',
            ])->default('earning');

            $table->enum('pay_type', [
                'fixed',
                'variable',
                'one_time',
                'other',
            ])->default('fixed');

            $table->enum('calculation_type', [
                'fixed_amount',
                'percentage',
            ])->default('fixed_amount');

            $table->decimal('percentage', 8, 4)->nullable();
            $table->decimal('monthly_amount', 15, 2)->nullable();
            $table->decimal('annual_amount', 15, 2)->nullable();

            $table->boolean('is_taxable')->default(true);
            $table->boolean('is_ctc_component')->default(true);
            $table->boolean('is_active')->default(true);

            $table->unsignedInteger('sort_order')->default(0);

            $table->text('notes')->nullable();

            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();

            $table->timestamps();

            $table->index(
                ['offer_id', 'component_type'],
                'ats_offer_comp_components_offer_type_index'
            );

            $table->index(
                ['offer_id', 'is_active', 'sort_order'],
                'ats_offer_comp_components_offer_active_sort_index'
            );

            $table
                ->foreign('offer_id')
                ->references('id')
                ->on('ats_offers')
                ->cascadeOnUpdate()
                ->cascadeOnDelete();

            $table
                ->foreign('created_by')
                ->references('id')
                ->on('users')
                ->cascadeOnUpdate()
                ->nullOnDelete();

            $table
                ->foreign('updated_by')
                ->references('id')
                ->on('users')
                ->cascadeOnUpdate()
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ats_offer_compensation_components');
    }
};
