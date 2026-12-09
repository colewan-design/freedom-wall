<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The app gets a random receipt for each post it sends and asks later
     * whether that post went up. Only the receipt's hash is stored, so a
     * submission still carries nothing that points back to a phone.
     */
    public function up(): void
    {
        Schema::table('submissions', function (Blueprint $table) {
            $table->char('receipt_hash', 64)->nullable();
            $table->index('receipt_hash', 'submissions_receipt_hash_index');
        });
    }

    public function down(): void
    {
        Schema::table('submissions', function (Blueprint $table) {
            $table->dropIndex('submissions_receipt_hash_index');
            $table->dropColumn('receipt_hash');
        });
    }
};
