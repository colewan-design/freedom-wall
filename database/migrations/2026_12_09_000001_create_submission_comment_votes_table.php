<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('submission_comment_votes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('submission_comment_id')->constrained()->cascadeOnDelete();
            $table->string('voter_token', 64);

            // +1 or -1, so a comment's score is one SUM.
            $table->tinyInteger('value');
            $table->timestamps();

            // Named by hand: the generated name is 66 characters and MySQL
            // caps identifiers at 64.
            $table->unique(['submission_comment_id', 'voter_token'], 'submission_comment_votes_voter_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('submission_comment_votes');
    }
};
