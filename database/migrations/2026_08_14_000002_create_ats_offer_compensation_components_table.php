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
            $table->decimal('annual_amount', 15, 2);
            $table->decimal('monthly_amount', 15, 2);
            $table->boolean('is_taxable')->default(false);

            $table->timestamps();

            $table->foreign('offer_id', 'ats_offer_comp_offer_fk')
                ->references('id')
                ->on('ats_offers')
                ->cascadeOnDelete();

            $table->index('offer_id', 'ats_offer_comp_offer_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ats_offer_compensation_components');
    }
};
