<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('rules', function ($table) {
            $table->string('supersede_reason')->nullable()->after('superseded_at');
        });

        // Backfill: rules superseded before this column existed are 'replaced'
        // (the only reason that pre-existed in the codebase).
        \Illuminate\Support\Facades\DB::statement(
            "UPDATE rules SET supersede_reason = 'replaced' WHERE superseded_at IS NOT NULL AND supersede_reason IS NULL"
        );
    }

    public function down(): void
    {
        Schema::table('rules', function ($table) {
            $table->dropColumn('supersede_reason');
        });
    }
};
