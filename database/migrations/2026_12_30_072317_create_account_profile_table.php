<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // which accounts are tracking which profiles
        Schema::create('account_profile', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained();
            $table->foreignId('profile_id')->constrained();
            $table->timestamps();
            $table->unique(['account_id', 'profile_id']);   // an account links a profile once
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_profile');
    }
};
