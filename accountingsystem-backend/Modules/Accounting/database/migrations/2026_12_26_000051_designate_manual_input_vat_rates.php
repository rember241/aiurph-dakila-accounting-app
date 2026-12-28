<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // An existing percentage (including 12%) does not establish recoverability.
        Schema::table('taxes', static function (Blueprint $table): void {
            $table->boolean('journal_input_vat')->default(false);
        });
    }

    public function down(): void
    {
        if (DB::table('taxes')->where('journal_input_vat', true)->exists()) {
            throw new RuntimeException('Retain the original input VAT designation, including archived rates.');
        }
        Schema::table('taxes', static function (Blueprint $table): void {
            $table->dropColumn('journal_input_vat');
        });
    }
};
