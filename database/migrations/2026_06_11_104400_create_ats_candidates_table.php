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
       Schema::create('ats_candidates', function (Blueprint $table) {
    $table->id();

    $table->foreignId('organization_id')->default(1)->constrained('ats_master_organizations')->cascadeOnDelete();
    $table->foreignId('created_by')->constrained('users')->cascadeOnDelete();

    $table->string('full_name');
    $table->string('email')->nullable();
    $table->string('mobile_country_code')->default('+91');
    $table->string('mobile_number')->nullable();

    $table->string('current_location')->nullable();
    $table->string('notice_period')->nullable();
    $table->string('gender')->nullable();
    $table->date('date_of_birth')->nullable();
    $table->string('linkedin_profile')->nullable();

    $table->decimal('current_ctc', 10, 2)->nullable();
    $table->string('current_ctc_currency')->default('INR');
    $table->string('current_ctc_unit')->default('LPA');

    $table->string('source')->nullable();
    $table->string('current_job_status')->nullable();
    $table->string('relocation_preference')->nullable();

    $table->text('notes')->nullable();
    $table->enum('status', ['draft', 'active', 'inactive'])->default('active');

    $table->timestamps();

    $table->unique(['organization_id', 'email']);
    $table->unique(['organization_id', 'mobile_number']);
});
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ats_candidates');
    }
};
