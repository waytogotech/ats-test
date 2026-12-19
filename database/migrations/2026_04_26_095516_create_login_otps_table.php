<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('login_otps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();

            $table->string('mobile_country_code', 10);
            $table->string('mobile_number', 20);

            $table->string('otp');
            $table->timestamp('expires_at');
            $table->timestamp('verified_at')->nullable();

            $table->timestamps();

            $table->index(['mobile_country_code', 'mobile_number']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('login_otps');
    }
};