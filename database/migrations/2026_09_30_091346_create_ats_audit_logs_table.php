<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ats_audit_logs', function (Blueprint $table) {
            $table->id();

            $table->unsignedBigInteger('organization_id');

            $table->string('module', 50);

            $table->string('entity_type', 100);

            $table->unsignedBigInteger('entity_id');

            $table->json('activity_logs');

            $table->timestamps();

            $table->unique(
                [
                    'organization_id',
                    'module',
                    'entity_type',
                    'entity_id',
                ],
                'ats_audit_logs_unique_entity'
            );

            $table->index(
                'module',
                'ats_audit_logs_module_index'
            );

            $table->index(
                'entity_type',
                'ats_audit_logs_entity_type_index'
            );

            $table->index(
                'entity_id',
                'ats_audit_logs_entity_id_index'
            );

            $table->index(
                [
                    'module',
                    'entity_type',
                    'entity_id',
                ],
                'ats_audit_logs_entity_lookup_index'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ats_audit_logs');
    }
};