<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * "Mute this person": whoever muted stops seeing that author's comments and
     * replies. Both sides are the anonymous tokens comments are already written
     * under, so muting reveals nothing about anyone, and the muted author is
     * never told.
     */
    public function up(): void
    {
        Schema::create('author_mutes', function (Blueprint $table) {
            $table->id();
            $table->string('muter_token', 64);
            $table->string('author_token', 64);
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['muter_token', 'author_token'], 'author_mutes_pair_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('author_mutes');
    }
};
