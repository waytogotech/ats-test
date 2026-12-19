<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table(
            'ats_email_approval_recipients',
            function (Blueprint $table) {

                $table->string('approval_token_hash', 64)
                    ->nullable()
                    ->unique('uq_email_approval_token_hash');

                $table->timestamp('token_expires_at')
                    ->nullable();

                $table->timestamp('token_used_at')
                    ->nullable();

                $table->timestamp('last_sent_at')
                    ->nullable();

                $table->unsignedSmallInteger('validity_days')
                    ->default(7);

                $table->enum('response_source', [
                    'email',
                    'manual',
                ])->nullable();

                $table->index(
                    'token_expires_at',
                    'idx_email_approval_token_expiry'
                );
            }
        );
    }

    public function down(): void
    {
        Schema::table(
            'ats_email_approval_recipients',
            function (Blueprint $table) {

                $table->dropUnique('uq_email_approval_token_hash');

                $table->dropIndex('idx_email_approval_token_expiry');

                $table->dropColumn([
                    'approval_token_hash',
                    'token_expires_at',
                    'token_used_at',
                    'last_sent_at',
                    'validity_days',
                    'response_source',
                ]);
            }
        );
    }
};
