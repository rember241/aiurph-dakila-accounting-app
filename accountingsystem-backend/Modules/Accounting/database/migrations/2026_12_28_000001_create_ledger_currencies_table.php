<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // No default and no backfill: absence is an unconfirmed ledger.
        Schema::create('ledger_currencies', function (Blueprint $table): void {
            $table->foreignUuid('company_id')->primary()->constrained('tenants')->restrictOnDelete();
            $table->string('code', 3);
            $table->string('version', 64);
            $table->foreignId('confirmed_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('confirmed_at');
        });
    }

    public function down(): void
    {
        if (DB::table('ledger_currencies')->exists()) {
            throw new RuntimeException('Retain confirmed ledger currencies and their audit evidence.');
        }
        Schema::dropIfExists('ledger_currencies');
    }
};
