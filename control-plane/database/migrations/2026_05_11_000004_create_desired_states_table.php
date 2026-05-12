<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('desired_states', function (Blueprint $table) {
            $table->uuid('charger_id')->primary();
            $table->integer('amperes');
            $table->uuid('source_rule_id')->nullable();
            $table->timestampTz('updated_at');

            $table->foreign('charger_id')->references('id')->on('chargers')->cascadeOnDelete();
            // source_rule_id is a soft reference; no FK constraint so resolver can write
            // allocations with rule IDs that pre-exist the rule row (eventual consistency).
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('desired_states');
    }
};
