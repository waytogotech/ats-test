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
       Schema::create('ats_mis_report_recipients', function (Blueprint $table) {
    $table->id();

    $table->unsignedBigInteger('organization_id');

    $table->string('name')
        ->nullable();

    $table->string('email');

    $table->boolean('is_active')
        ->default(true);

    $table->timestamps();

    $table->unique([
        'organization_id',
        'email',
    ], 'ats_mis_recipient_org_email_unique');

    $table->index([
        'organization_id',
        'is_active',
    ]);
});
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ats_mis_report_recipients');
    }
};
