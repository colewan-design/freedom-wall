<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Reports against live wall posts. Posts are read before they go up, but
     * moderators miss things, so readers get the same Report button comments
     * and threads already have.
     */
    public function up(): void
    {
        Schema::create('submission_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('submission_id')->constrained()->cascadeOnDelete();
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
        Schema::dropIfExists('submission_reports');
    }
};
