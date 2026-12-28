<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('financial_command_receipts', function (Blueprint $table) {
            $table->uuid('company_id');
            $table->char('key_hash', 64);
            $table->primary(['company_id', 'key_hash']);
            $table->longText('encrypted_result')->nullable();
            $table->timestampTz('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        if (DB::table('financial_command_receipts')->exists()) {
            throw new RuntimeException('Retain financial command receipts to prevent replay of committed writes.');
        }
        Schema::dropIfExists('financial_command_receipts');
    }
};
