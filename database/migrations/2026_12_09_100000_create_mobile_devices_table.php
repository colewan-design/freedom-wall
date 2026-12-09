<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One row per installed copy of the Android app, created when it passes
     * the Turnstile check-in. The phone holds a random id and key; only a hash
     * of the key is kept here, so a leaked table can't impersonate anyone.
     */
    public function up(): void
    {
        Schema::create('mobile_devices', function (Blueprint $table) {
            $table->id();
            $table->uuid('device_id')->unique();
            $table->char('key_hash', 64);
            $table->unsignedInteger('app_version_code')->nullable();

            // The chat room's name for this phone, which the website keeps in
            // the session instead.
            $table->string('chat_nickname', 20)->nullable();

            $table->string('ip_hash')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mobile_devices');
    }
};
