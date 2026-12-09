<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('submission_comments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('submission_id')->constrained()->cascadeOnDelete();
            $table->foreignId('parent_id')->nullable()->constrained('submission_comments')->cascadeOnDelete();

            // Stored rather than walked up the chain: the tree is read on every
            // page load and written once, and the indent cap has to be checked
            // before a comment is accepted.
            $table->unsignedTinyInteger('depth')->default(0);

            $table->text('body');

            // held: the risk check stopped it at the door and a moderator has
            // not looked yet. hidden: a moderator took it down. Only visible
            // comments are shown to anyone but their author.
            $table->enum('status', ['visible', 'held', 'hidden'])->default('visible');

            $table->string('author_token', 64);
            $table->string('ip_hash');
            $table->timestamp('created_at')->useCurrent();

            $table->index(['submission_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('submission_comments');
    }
};
