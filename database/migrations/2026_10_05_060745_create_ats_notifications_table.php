<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('ats_notifications', function (Blueprint $table) {
    $table->id();

    $table->unsignedBigInteger('organization_id')->nullable();

    $table->unsignedBigInteger('user_id');

    $table->unsignedBigInteger('created_by')->nullable();

    $table->string('module', 100)->nullable();

    $table->string('process', 100)->nullable();

    $table->string('type', 100)->nullable();

    $table->string('title');

    $table->text('message')->nullable();

    $table->string('entity_type', 100)->nullable();

    $table->unsignedBigInteger('entity_id')->nullable();

    $table->json('data')->nullable();

    $table->json('redirect_data')->nullable();

    $table->boolean('is_read')
        ->default(false);

    $table->timestamp('read_at')
        ->nullable();

    $table->timestamps();

    $table->index([
        'organization_id',
        'user_id',
        'is_read',
    ]);

    $table->index([
        'module',
        'process',
    ]);
});
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ats_notifications');
    }
};
