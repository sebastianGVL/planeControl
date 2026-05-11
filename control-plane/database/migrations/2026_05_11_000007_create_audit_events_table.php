<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('audit_events', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('type');
            $table->uuid('charger_id')->nullable();
            $table->uuid('group_id')->nullable();
            $table->uuid('rule_id')->nullable();
            $table->jsonb('payload');
            $table->timestampTz('occurred_at')->useCurrent();

            $table->index(['charger_id', 'occurred_at']);
            $table->index(['rule_id', 'occurred_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_events');
    }
};
