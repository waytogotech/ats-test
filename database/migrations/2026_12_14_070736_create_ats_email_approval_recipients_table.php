<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ats_email_approval_recipients', function (Blueprint $table) {

            $table->id();

            $table->unsignedBigInteger('email_approval_id');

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

            $table->enum('status', [
                'pending',
                'approved',
                'rejected',
            ])->default('pending');

            $table->timestamp('email_sent_at')->nullable();

            $table->unsignedInteger('send_count')->default(0);

            $table->unsignedBigInteger('reviewed_by')->nullable();

            $table->timestamp('reviewed_at')->nullable();

            $table->text('remarks')->nullable();

            $table->timestamps();

            $table->unique(
                [
                    'email_approval_id',
                    'recipient_type',
                    'recipient_id',
                ],
                'uq_email_approval_recipient'
            );

            $table->unique(
                [
                    'email_approval_id',
                    'email',
                ],
                'uq_email_approval_email'
            );

            $table->index('status');

            $table->index('email_status');

            $table->foreign(
                'email_approval_id',
                'fk_email_approval_recipient'
            )
                ->references('id')
                ->on('ats_email_approvals')
                ->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ats_email_approval_recipients');
    }
};
