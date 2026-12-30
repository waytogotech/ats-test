<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(
            'ats_email_approval_batch_deliveries',
            function (Blueprint $table) {

                $table->id();

                $table->unsignedBigInteger('batch_id');

                $table->unsignedBigInteger(
                    'batch_recipient_id'
                )->nullable();

                $table->string('delivery_type', 30);

                $table->json('batch_item_ids');

                $table->string(
                    'approval_token_hash',
                    64
                )->nullable()->unique();

                $table->timestamp(
                    'token_expires_at'
                )->nullable();

                $table->string('email_status', 30)
                    ->default('pending');

                $table->text('failure_reason')
                    ->nullable();

                $table->timestamp('email_sent_at')
                    ->nullable();

                $table->unsignedBigInteger('created_by');

                $table->timestamps();

                $table->index(
                    ['batch_id', 'batch_recipient_id'],
                    'email_batch_delivery_recipient_idx'
                );

                $table->index(
                    ['batch_id', 'email_status'],
                    'email_batch_delivery_status_idx'
                );
            }
        );
    }

    public function down(): void
    {
        Schema::dropIfExists(
            'ats_email_approval_batch_deliveries'
        );
    }
};