<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fast_resume_import_batches', function (Blueprint $table) {
            if (! Schema::hasColumn('fast_resume_import_batches', 'ready_files')) {
                $table->unsignedInteger('ready_files')->default(0)->after('processed_files');
            }
            if (! Schema::hasColumn('fast_resume_import_batches', 'error_files')) {
                $table->unsignedInteger('error_files')->default(0)->after('ready_files');
            }
            if (! Schema::hasColumn('fast_resume_import_batches', 'duplicate_files')) {
                $table->unsignedInteger('duplicate_files')->default(0)->after('existing_files');
            }
            if (! Schema::hasColumn('fast_resume_import_batches', 'save_started_at')) {
                $table->timestamp('save_started_at')->nullable()->after('completed_at');
            }
            if (! Schema::hasColumn('fast_resume_import_batches', 'save_completed_at')) {
                $table->timestamp('save_completed_at')->nullable()->after('save_started_at');
            }
        });

        Schema::table('fast_resume_import_items', function (Blueprint $table) {
            if (! Schema::hasColumn('fast_resume_import_items', 'parse_status')) {
                $table->string('parse_status', 30)->default('pending')->index()->after('status');
            }
            if (! Schema::hasColumn('fast_resume_import_items', 'classification')) {
                $table->string('classification', 30)->default('new')->index()->after('parse_status');
            }
            if (! Schema::hasColumn('fast_resume_import_items', 'parsed_data')) {
                $table->json('parsed_data')->nullable()->after('classification');
            }
            if (! Schema::hasColumn('fast_resume_import_items', 'accuracy_matched')) {
                $table->unsignedTinyInteger('accuracy_matched')->nullable()->after('parsed_data');
            }
            if (! Schema::hasColumn('fast_resume_import_items', 'candidate_email')) {
                $table->string('candidate_email')->nullable()->index()->after('parsed_data');
            }
            if (! Schema::hasColumn('fast_resume_import_items', 'candidate_mobile')) {
                $table->string('candidate_mobile', 30)->nullable()->index()->after('candidate_email');
            }
            if (! Schema::hasColumn('fast_resume_import_items', 'existing_candidate_id')) {
                $table->unsignedBigInteger('existing_candidate_id')->nullable()->index()->after('candidate_id');
            }
            if (! Schema::hasColumn('fast_resume_import_items', 'duplicate_item_id')) {
                $table->unsignedBigInteger('duplicate_item_id')->nullable()->index()->after('existing_candidate_id');
            }
            if (! Schema::hasColumn('fast_resume_import_items', 'saved_candidate_id')) {
                $table->unsignedBigInteger('saved_candidate_id')->nullable()->index()->after('duplicate_item_id');
            }
            if (! Schema::hasColumn('fast_resume_import_items', 'parsed_at')) {
                $table->timestamp('parsed_at')->nullable()->after('processed_at');
            }
            if (! Schema::hasColumn('fast_resume_import_items', 'saved_at')) {
                $table->timestamp('saved_at')->nullable()->after('parsed_at');
            }
        });
    }

    public function down(): void
    {
        Schema::table('fast_resume_import_batches', function (Blueprint $table) {
            foreach (['ready_files', 'error_files', 'duplicate_files', 'save_started_at', 'save_completed_at'] as $column) {
                if (Schema::hasColumn('fast_resume_import_batches', $column)) {
                    $table->dropColumn($column);
                }
            }
        });

        Schema::table('fast_resume_import_items', function (Blueprint $table) {
            foreach ([
                'parse_status',
                'classification',
                'parsed_data',
                'accuracy_matched',
                'candidate_email',
                'candidate_mobile',
                'existing_candidate_id',
                'duplicate_item_id',
                'saved_candidate_id',
                'parsed_at',
                'saved_at',
            ] as $column) {
                if (Schema::hasColumn('fast_resume_import_items', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
