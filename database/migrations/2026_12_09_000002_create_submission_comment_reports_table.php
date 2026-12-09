<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('submission_comment_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('submission_comment_id')->constrained()->cascadeOnDelete();

            // A reader's reason, or "auto-held" when the risk check filed it.
            $table->string('reason', 40);
            $table->string('reporter_token', 64);
            $table->string('ip_hash');
            $table->enum('status', ['open', 'resolved'])->default('open');
            $table->timestamp('created_at')->useCurrent();

            $table->index(['status', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('submission_comment_reports');
    }
};
