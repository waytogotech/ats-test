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
       Schema::create('ats_otp_verifications', function (Blueprint $table) {
    $table->id();
    $table->string('email')->nullable();
    $table->string('mobile_country_code')->default('+91');
    $table->string('mobile_number')->nullable();
    $table->string('type')->default('recruiter'); // recruiter/user
    $table->string('otp');
    $table->enum('purpose', ['email', 'mobile']);
    $table->timestamp('expires_at')->nullable();
    $table->timestamp('verified_at')->nullable();
    $table->timestamps();
});
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ats_otp_verifications');
    }
};
