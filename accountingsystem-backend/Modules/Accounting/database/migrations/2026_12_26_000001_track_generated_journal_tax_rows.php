<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('journal_items', function (Blueprint $table) {
            // Null means the line predates provenance tracking. Never guess from its description.
            $table->boolean('is_generated_input_vat')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('journal_items')->whereNotNull('is_generated_input_vat')->exists()) {
            throw new RuntimeException('Retain manual and generated journal tax provenance.');
        }
        Schema::table('journal_items', function (Blueprint $table) {
            $table->dropColumn('is_generated_input_vat');
        });
    }
};
