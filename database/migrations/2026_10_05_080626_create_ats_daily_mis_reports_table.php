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
        Schema::create('ats_daily_mis_reports', function (Blueprint $table) {
    $table->id();

    $table->unsignedBigInteger('organization_id');

    $table->date('report_date');

    $table->dateTime('from_datetime');

    $table->dateTime('to_datetime');

    $table->json('metrics')
        ->nullable();

    $table->json('recipients')
        ->nullable();

    $table->string('status', 50)
        ->default('pending');

    $table->timestamp('generated_at')
        ->nullable();

    $table->timestamp('sent_at')
        ->nullable();

    $table->text('error_message')
        ->nullable();

    $table->timestamps();

    $table->unique([
        'organization_id',
        'report_date',
    ], 'ats_daily_mis_org_date_unique');

    $table->index([
        'organization_id',
        'status',
    ]);
});
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ats_daily_mis_reports');
    }
};
