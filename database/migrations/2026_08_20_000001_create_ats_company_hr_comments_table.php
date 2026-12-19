<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ats_company_hr_comments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('hr_contact_id');
            $table->unsignedBigInteger('commented_by');
            $table->text('comment');
            $table->timestamps();

            $table->foreign('hr_contact_id')
                ->references('id')
                ->on('ats_company_hr_contacts')
                ->cascadeOnDelete();

            $table->foreign('commented_by')
                ->references('id')
                ->on('users')
                ->cascadeOnDelete();

            $table->index(['hr_contact_id', 'created_at']);
            $table->index('commented_by');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ats_company_hr_comments');
    }
};
