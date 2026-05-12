<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('applied_states', function (Blueprint $table) {
            $table->uuid('charger_id')->primary();
            $table->integer('amperes')->nullable();
            $table->timestampTz('applied_at')->nullable();
            $table->integer('retry_count')->default(0);
            $table->text('last_error')->nullable();
            $table->boolean('dirty')->default(false);
            $table->timestampTz('next_attempt_at')->nullable();

            $table->foreign('charger_id')->references('id')->on('chargers')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('applied_states');
    }
};
