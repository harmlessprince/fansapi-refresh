<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('refresh_attempts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('profile_id')->constrained();
            $table->foreignId('account_id')->constrained();   // the account whose login made this fetch
            $table->uuid('job_uuid');
            $table->unsignedTinyInteger('attempt');
            $table->string('outcome')->nullable();   // saved, stale_ignored, invalid, rate_limited, server_error, timeout, not_found
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->string('error')->nullable();
            $table->unsignedBigInteger('revision_seen')->nullable();
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
            $table->index(['profile_id', 'started_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('refresh_attempts');
    }
};
