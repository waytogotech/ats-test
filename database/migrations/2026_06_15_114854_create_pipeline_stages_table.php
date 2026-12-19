<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ats_pipeline_stages', function (Blueprint $table) {
            $table->id();

            $table->unsignedBigInteger('pipeline_id');

            $table->string('name', 100);
            $table->string('slug', 120);

            $table->integer('sort_order')->default(1);
            $table->boolean('is_required')->default(false);

            /*
            |--------------------------------------------------------------------------
            | Interview workflow rules
            |--------------------------------------------------------------------------
            */
            $table
                ->boolean('requires_interview_schedule')
                ->default(false);

            $table
                ->boolean('requires_interview_completion')
                ->default(false);

            /*
            |--------------------------------------------------------------------------
            | Stage identification flags
            |--------------------------------------------------------------------------
            */
            $table
                ->boolean('is_rejection_stage')
                ->default(false);

            $table
                ->boolean('is_hired_stage')
                ->default(false);

            $table
                ->boolean('is_offer_stage')
                ->default(false);

            $table
                ->enum('status', [
                    'active',
                    'inactive',
                ])
                ->default('active');

            $table->timestamps();

            /*
            |--------------------------------------------------------------------------
            | Foreign key
            |--------------------------------------------------------------------------
            */
            $table
                ->foreign('pipeline_id')
                ->references('id')
                ->on('ats_pipelines')
                ->cascadeOnUpdate()
                ->cascadeOnDelete();

            /*
            |--------------------------------------------------------------------------
            | Indexes
            |--------------------------------------------------------------------------
            */
            $table->index(
                [
                    'pipeline_id',
                    'requires_interview_schedule',
                    'requires_interview_completion',
                ],
                'pipeline_stage_interview_rules_index'
            );

            $table->index(
                [
                    'pipeline_id',
                    'is_offer_stage',
                ],
                'pipeline_stage_offer_index'
            );

            $table->index(
                [
                    'pipeline_id',
                    'is_rejection_stage',
                ],
                'pipeline_stage_rejection_index'
            );

            $table->index(
                [
                    'pipeline_id',
                    'is_hired_stage',
                ],
                'pipeline_stage_hired_index'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ats_pipeline_stages');
    }
};
