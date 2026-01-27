<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('movements', function (Blueprint $table) {
            // Kolom untuk menyimpan qty asli sebelum diedit pertama kali
            $table->integer('original_qty')->nullable()->after('qty');
            
            // Catatan kenapa direvisi
            $table->string('revision_note')->nullable()->after('original_qty');
            
            // Siapa yang merevisi & kapan
            $table->timestamp('revised_at')->nullable()->after('updated_at');
            $table->foreignId('revised_by')->nullable()->constrained('users')->nullOnDelete()->after('revised_at');
            
            // Flag sederhana untuk penanda di UI
            $table->boolean('is_revised')->default(false)->after('revised_by');
        });
    }

    public function down(): void
    {
        Schema::table('movements', function (Blueprint $table) {
            $table->dropForeign(['revised_by']);
            $table->dropColumn(['original_qty', 'revision_note', 'revised_at', 'revised_by', 'is_revised']);
        });
    }
};