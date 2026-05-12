<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('charger_work_queue', function (Blueprint $table) {
            $table->uuid('charger_id')->primary();
            $table->timestampTz('enqueued_at')->useCurrent();
            $table->timestampTz('claimed_at')->nullable();
            $table->string('claimed_by')->nullable();
            $table->boolean('dirty')->default(false);
            $table->timestampTz('next_attempt_at')->nullable();

            $table->foreign('charger_id')->references('id')->on('chargers')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('charger_work_queue');
    }
};
