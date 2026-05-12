<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    /**
     * Bump precision of system-view timestamps from timestamp(0) to timestamp(3)
     * (millisecond resolution) so the UI can render sub-second timing useful for
     * debugging the outbox / reconciler / scheduler pipelines.
     */
    public function up(): void
    {
        $columns = [
            'outbox_events'        => ['created_at', 'claimed_at', 'processed_at'],
            'charger_work_queue'   => ['enqueued_at', 'claimed_at', 'next_attempt_at'],
            'scheduled_reconciles' => ['fire_at', 'fired_at', 'claimed_at'],
            'shard_leases'         => ['expires_at', 'renewed_at'],
        ];

        foreach ($columns as $table => $cols) {
            foreach ($cols as $col) {
                DB::statement("ALTER TABLE {$table} ALTER COLUMN {$col} TYPE timestamp(3) with time zone USING {$col}::timestamptz(3)");
            }
        }

        // outbox_events.created_at had a useCurrent() default at second precision;
        // re-pin it at ms precision so newly inserted rows pick up ms now.
        DB::statement("ALTER TABLE outbox_events ALTER COLUMN created_at SET DEFAULT CURRENT_TIMESTAMP(3)");
    }

    public function down(): void
    {
        $columns = [
            'outbox_events'        => ['created_at', 'claimed_at', 'processed_at'],
            'charger_work_queue'   => ['enqueued_at', 'claimed_at', 'next_attempt_at'],
            'scheduled_reconciles' => ['fire_at', 'fired_at', 'claimed_at'],
            'shard_leases'         => ['expires_at', 'renewed_at'],
        ];

        foreach ($columns as $table => $cols) {
            foreach ($cols as $col) {
                DB::statement("ALTER TABLE {$table} ALTER COLUMN {$col} TYPE timestamp(0) with time zone USING {$col}::timestamptz(0)");
            }
        }

        DB::statement("ALTER TABLE outbox_events ALTER COLUMN created_at SET DEFAULT CURRENT_TIMESTAMP");
    }
};
