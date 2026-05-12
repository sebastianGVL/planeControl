<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('scheduled_reconciles', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('group_id');
            $table->timestampTz('fire_at');
            $table->string('reason');
            $table->uuid('source_rule_id')->nullable();
            $table->timestampTz('claimed_at')->nullable();
            $table->timestampTz('fired_at')->nullable();

            $table->foreign('group_id')->references('id')->on('groups')->cascadeOnDelete();
            $table->foreign('source_rule_id')->references('id')->on('rules')->cascadeOnDelete();
        });

        DB::statement('
            CREATE INDEX scheduled_reconciles_due
            ON scheduled_reconciles (fire_at)
            WHERE fired_at IS NULL
        ');
    }

    public function down(): void
    {
        Schema::dropIfExists('scheduled_reconciles');
    }
};
