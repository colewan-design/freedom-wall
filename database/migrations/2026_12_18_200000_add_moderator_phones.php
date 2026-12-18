<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Moderator phones. A phone becomes one by redeeming a short-lived code made
 * in the web dashboard; from then on it can moderate from the app and gets
 * the urgent self-harm and high-risk alerts. Only these phones ever send the
 * server a push token: student phones stay on anonymous topics.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mobile_devices', function (Blueprint $table) {
            $table->foreignId('moderator_user_id')->nullable()->after('chat_nickname')
                ->constrained('users')->nullOnDelete();
            $table->timestamp('moderator_paired_at')->nullable()->after('moderator_user_id');
            $table->string('push_token', 255)->nullable()->after('moderator_paired_at');
        });

        Schema::create('moderator_pairing_codes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->char('code_hash', 64)->index();
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('moderator_pairing_codes');

        Schema::table('mobile_devices', function (Blueprint $table) {
            $table->dropConstrainedForeignId('moderator_user_id');
            $table->dropColumn(['moderator_paired_at', 'push_token']);
        });
    }
};
