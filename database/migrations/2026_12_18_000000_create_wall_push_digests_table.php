<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('wall_push_digests', function (Blueprint $table) {
            $table->id();
            $table->timestamp('covered_until');
            $table->unsignedInteger('post_count')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wall_push_digests');
    }
};
