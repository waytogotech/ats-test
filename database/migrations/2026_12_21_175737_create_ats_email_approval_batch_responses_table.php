<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ats_email_approval_batch_responses', function (Blueprint $table) {

            $table->id();

            $table->unsignedBigInteger('batch_item_id');

            $table->unsignedBigInteger('batch_recipient_id');

            $table->enum('status', [
                'pending',
                'approved',
                'rejected',
            ])->default('pending');

            $table->unsignedBigInteger('reviewed_by')->nullable();

            $table->timestamp('reviewed_at')->nullable();

            $table->text('remarks')->nullable();

            $table->enum('response_source', [
                'email',
                'manual',
            ])->nullable();

            $table->timestamps();

            $table->foreign('batch_item_id', 'fk_eabres_item')
                ->references('id')
                ->on('ats_email_approval_batch_items')
                ->restrictOnDelete();

            $table->foreign('batch_recipient_id', 'fk_eabres_recipient')
                ->references('id')
                ->on('ats_email_approval_batch_recipients')
                ->restrictOnDelete();

            $table->unique(
                ['batch_item_id', 'batch_recipient_id'],
                'uq_eabres_item_recipient'
            );

            $table->index(
                ['batch_item_id', 'status'],
                'idx_eabres_item_status'
            );

            $table->index(
                ['batch_recipient_id', 'status'],
                'idx_eabres_recipient_status'
            );

            $table->index('reviewed_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ats_email_approval_batch_responses');
    }
};
