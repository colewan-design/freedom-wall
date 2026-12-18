<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Chat gets what threads and wall comments already have: an author token, so
 * a reader can mute someone, a status, so a moderator can take a message down
 * without deleting it, and a report queue. Messages sent before this have no
 * token; they can still be reported and hidden, just not muted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('chat_messages', function (Blueprint $table) {
            $table->string('author_token', 64)->nullable()->after('content');
            $table->string('status', 16)->default('visible')->after('author_token');
        });

        Schema::create('chat_message_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('chat_message_id')->constrained('chat_messages')->cascadeOnDelete();
            $table->string('reason', 32);
            $table->string('reporter_token', 64);
            $table->string('ip_hash');
            $table->string('status', 16)->default('open');
            $table->timestamp('created_at')->useCurrent();

            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chat_message_reports');

        Schema::table('chat_messages', function (Blueprint $table) {
            $table->dropColumn(['author_token', 'status']);
        });
    }
};
