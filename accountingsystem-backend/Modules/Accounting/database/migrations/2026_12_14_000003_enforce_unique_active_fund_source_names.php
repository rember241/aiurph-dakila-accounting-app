<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Fund source names identify a dimension on every journal entry, so an
     * active name must be unique per company. The comparison is
     * case-insensitive ("Cash" and "cash" are the same fund) and ignores
     * soft-deleted rows so legacy archived records never block a new one.
     */
    public function up(): void
    {
        if (DB::table('fund_sources')->whereNull('deleted_at')->whereNotNull('company_id')
            ->select('company_id')->groupBy('company_id', DB::raw('lower(name)'))->havingRaw('count(*) > 1')->exists()) {
            throw new RuntimeException('Review duplicate fund names within each company before upgrading. Existing fund links must be preserved.');
        }

        DB::statement(
            'CREATE UNIQUE INDEX fund_sources_company_active_name_unique
             ON fund_sources (company_id, lower(name))
             WHERE deleted_at IS NULL'
        );
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS fund_sources_company_active_name_unique');
    }
};
