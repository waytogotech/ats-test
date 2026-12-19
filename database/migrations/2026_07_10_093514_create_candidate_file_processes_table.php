<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ats_candidate_file_processes', function (Blueprint $table) {
            $table->id();

            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('created_by');

            $table->enum('type', [
                'import',
                'export',
            ]);

            $table->enum('status', [
                'pending',
                'processing',
                'completed',
                'completed_with_errors',
                'failed',
            ])->default('pending');

            $table->string('original_file_name')->nullable();

            /*
            |--------------------------------------------------------------------------
            | Import duplicate protection
            |--------------------------------------------------------------------------
            | SHA-256 hash of uploaded file content.
            */
            $table->string('file_hash', 64)->nullable();

            /*
            |--------------------------------------------------------------------------
            | Export continuation identification
            |--------------------------------------------------------------------------
            | SHA-256 hash generated from normalized export filters.
            */
            $table->string('filter_hash', 64)->nullable();

            $table->string('stored_file_path')->nullable();
            $table->string('output_file_path')->nullable();

            /*
            |--------------------------------------------------------------------------
            | Process counters
            |--------------------------------------------------------------------------
            */
            $table->unsignedBigInteger('total_rows')->default(0);
            $table->unsignedBigInteger('processed_rows')->default(0);
            $table->unsignedBigInteger('success_rows')->default(0);
            $table->unsignedBigInteger('failed_rows')->default(0);

            /*
            |--------------------------------------------------------------------------
            | Export limits and continuation
            |--------------------------------------------------------------------------
            */
            $table->unsignedInteger('requested_rows')->default(0);

            $table->unsignedBigInteger('start_offset')->default(0);
            $table->unsignedBigInteger('end_offset')->default(0);

            $table->json('filters')->nullable();
            $table->json('errors')->nullable();

            $table->text('failure_message')->nullable();

            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();

            $table->timestamps();

            /*
            |--------------------------------------------------------------------------
            | Foreign keys
            |--------------------------------------------------------------------------
            */
            $table->foreign('organization_id')
                ->references('id')
                ->on('ats_master_organizations')
                ->cascadeOnDelete();

            $table->foreign('created_by')
                ->references('id')
                ->on('users')
                ->cascadeOnDelete();

            /*
            |--------------------------------------------------------------------------
            | General process indexes
            |--------------------------------------------------------------------------
            */
            $table->index(
                [
                    'organization_id',
                    'created_by',
                    'type',
                ],
                'ats_candidate_file_process_owner_type_index'
            );

            $table->index(
                [
                    'status',
                    'created_at',
                ],
                'ats_candidate_file_process_status_index'
            );

            /*
            |--------------------------------------------------------------------------
            | Daily export quota lookup
            |--------------------------------------------------------------------------
            */
            $table->index(
                [
                    'created_by',
                    'type',
                    'status',
                    'created_at',
                ],
                'ats_candidate_file_process_daily_export_index'
            );

            /*
            |--------------------------------------------------------------------------
            | Continuation export lookup
            |--------------------------------------------------------------------------
            */
            $table->index(
                [
                    'organization_id',
                    'created_by',
                    'type',
                    'status',
                    'filter_hash',
                    'created_at',
                ],
                'ats_candidate_export_continuation_index'
            );

            /*
            |--------------------------------------------------------------------------
            | Same uploaded import file cannot be processed twice
            |--------------------------------------------------------------------------
            */
            $table->unique(
                [
                    'organization_id',
                    'type',
                    'file_hash',
                ],
                'ats_candidate_file_process_file_hash_unique'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ats_candidate_file_processes');
    }
};
