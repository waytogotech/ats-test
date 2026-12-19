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
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('first_name');
            $table->string('last_name')->nullable();
            $table->string('mobile_country_code', 10)
                ->default('+91');
            $table->string('mobile_number', 20)
                ->unique();
            $table->string('avatar')->nullable();
            $table->string('status')->default('active');
            $table->foreignId('organization_id')->nullable()->constrained('organizations');
            $table->unsignedBigInteger('created_by')->nullable()->after('organization_id');
            $table->string('email')->unique();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            $table->rememberToken();
            $table->timestamps();
            Schema::table('users', function (Blueprint $table) {
    $table->foreignId('organization_id')
          ->nullable()
          ->after('id')
          ->constrained('organizations')
          ->nullOnDelete();
});
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('users');
    }
};
