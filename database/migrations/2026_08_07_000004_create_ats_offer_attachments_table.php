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
            $table->string('file_type', 100)->nullable();
            $table->unsignedBigInteger('file_size')->nullable();

            $table->unsignedBigInteger('uploaded_by')->nullable();

            $table->timestamps();

            $table->index(
                'offer_id',
                'ats_offer_attachments_offer_id_index'
            );

            $table->index(
                'uploaded_by',
                'ats_offer_attachments_uploaded_by_index'
            );

            $table
                ->foreign('offer_id')
                ->references('id')
                ->on('ats_offers')
                ->cascadeOnUpdate()
                ->cascadeOnDelete();

            $table
                ->foreign('uploaded_by')
                ->references('id')
                ->on('users')
                ->cascadeOnUpdate()
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ats_offer_attachments');
    }
};
