<?php

use Illuminate\Database\Migrations\Migration;

/**
 * Historical migration identifier. Keep existing wallet accounts intact.
 */
return new class extends Migration {
    public function up(): void
    {
        // intentionally empty — see migration 000003 for the replacement
    }

    public function down(): void
    {
        // intentionally empty
    }
};
