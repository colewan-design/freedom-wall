<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One row per Android APK published with `php artisan app:publish-release`.
     * The app asks /api/v1/app/latest for the newest row on its channel and
     * updates itself from /app/download/{version_code}; the file itself lives
     * on the `releases` disk, outside public/ and outside git.
     */
    public function up(): void
    {
        Schema::create('app_releases', function (Blueprint $table) {
            $table->id();

            // The build's versionCode. Android compares these, never names, and
            // a published code always means the same bytes.
            $table->unsignedInteger('version_code')->unique();
            $table->string('version_name', 40);
            $table->string('channel', 10)->default('beta');

            $table->string('path');
            // The phone checks the download against this before installing.
            $table->char('sha256', 64);
            $table->unsignedBigInteger('size_bytes');
            $table->text('notes')->nullable();
            // Downloads from a browser (people installing it) and from the
            // in-app updater (copies already installed), kept apart so the
            // public count is installs, not update checks.
            $table->unsignedInteger('download_count')->default(0);
            $table->unsignedInteger('update_count')->default(0);

            $table->timestamp('published_at')->nullable();
            $table->timestamps();

            $table->index(['channel', 'version_code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('app_releases');
    }
};
