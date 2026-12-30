<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // the fields OnlyFans returns for a public profile; likes and revision stay where they were
        Schema::table('profiles', function (Blueprint $table) {
            $table->unsignedBigInteger('onlyfans_id')->nullable()->after('username');
            $table->string('display_name')->nullable()->after('onlyfans_id');
            $table->boolean('is_verified')->nullable()->after('display_name');
            $table->timestamp('joined_at')->nullable()->after('is_verified');
            $table->string('location')->nullable()->after('joined_at');
            $table->string('website')->nullable()->after('location');
            $table->string('avatar_url', 500)->nullable()->after('website');
            $table->string('header_url', 500)->nullable()->after('avatar_url');
            $table->unsignedInteger('posts_count')->nullable()->after('header_url');
            $table->unsignedInteger('photos_count')->nullable()->after('posts_count');
            $table->unsignedInteger('videos_count')->nullable()->after('photos_count');
            $table->unsignedInteger('media_count')->nullable()->after('videos_count');
        });
    }

    public function down(): void
    {
        Schema::table('profiles', function (Blueprint $table) {
            $table->dropColumn([
                'onlyfans_id', 'display_name', 'is_verified', 'joined_at', 'location', 'website',
                'avatar_url', 'header_url', 'posts_count', 'photos_count', 'videos_count', 'media_count',
            ]);
        });
    }
};
