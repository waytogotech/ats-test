<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ats_email_approval_batch_recipients', function (Blueprint $table) {

            $table->id();

            $table->unsignedBigInteger('batch_id');

            $table->enum('recipient_type', [
                'internal_owner',
                'external_hr',
            ]);

            $table->unsignedBigInteger('recipient_id');

            $table->string('name');
            $table->string('email');

            $table->enum('email_status', [
                'pending',
                'sent',
                'failed',
            ])->default('pending');

            $table->unsignedInteger('send_count')->default(0);

            $table->string('approval_token_hash', 64)->nullable();

            $table->timestamp('token_expires_at')->nullable();

            $table->timestamp('email_sent_at')->nullable();

            $table->timestamp('last_sent_at')->nullable();

            $table->timestamp('last_responded_at')->nullable();

            $table->text('failure_reason')->nullable();

            $table->timestamps();

            $table->foreign('batch_id', 'fk_eabr_batch')
                ->references('id')
                ->on('ats_email_approval_batches')
                ->restrictOnDelete();

            $table->unique(
                ['batch_id', 'recipient_type', 'recipient_id'],
                'uq_eabr_recipient'
            );

            $table->unique(
                ['batch_id', 'email'],
                'uq_eabr_email'
            );

            $table->unique(
                'approval_token_hash',
                'uq_eabr_token'
            );

            $table->index('email_status');
            $table->index('token_expires_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ats_email_approval_batch_recipients');
    }
};
