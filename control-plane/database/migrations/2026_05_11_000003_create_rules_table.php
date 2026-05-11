<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('rules', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('group_id');
            $table->string('source');
            $table->string('type');                                  // RuleType backed enum value
            $table->integer('priority');
            $table->string('status')->default('active');             // 'active' | 'paused'
            $table->jsonb('params');
            $table->timestampTz('effective_from')->nullable();
            $table->timestampTz('effective_until')->nullable();
            $table->timestampTz('superseded_at')->nullable();
            $table->string('paused_by')->nullable();
            $table->text('pause_reason')->nullable();
            $table->timestampTz('paused_until')->nullable();
            $table->timestampsTz();

            $table->foreign('group_id')->references('id')->on('groups')->cascadeOnDelete();
        });

        // §6.1: at most one active (not-superseded) rule per (group, source).
        // Enforced in the store via a partial unique index — not just app code.
        DB::statement('
            CREATE UNIQUE INDEX rules_one_active_per_source
            ON rules (group_id, source)
            WHERE superseded_at IS NULL
        ');

        // §5.3 walk order index — descending priority, descending created_at.
        DB::statement('
            CREATE INDEX rules_active_by_group
            ON rules (group_id, priority DESC, created_at DESC)
            WHERE superseded_at IS NULL AND status = \'active\'
        ');
    }

    public function down(): void
    {
        Schema::dropIfExists('rules');
    }
};
