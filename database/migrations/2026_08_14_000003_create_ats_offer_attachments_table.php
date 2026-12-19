<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ats_offer_attachments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('offer_id');

            $table->string('file_name', 255);
            $table->string('file_path', 1000);
            $table->string('file_type', 255)->nullable();
            $table->unsignedBigInteger('file_size')->nullable();

            $table->timestamps();

            $table->foreign('offer_id', 'ats_offer_attachment_offer_fk')
                ->references('id')
                ->on('ats_offers')
                ->cascadeOnDelete();

            $table->index('offer_id', 'ats_offer_attachment_offer_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ats_offer_attachments');
    }
};
