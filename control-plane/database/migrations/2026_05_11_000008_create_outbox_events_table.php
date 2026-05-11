<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('outbox_events', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('type');                                  // 'rule_changed' | 'desired_changed'
            $table->uuid('group_id');
            $table->jsonb('payload');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('claimed_at')->nullable();
            $table->timestampTz('processed_at')->nullable();
        });

        DB::statement('
            CREATE INDEX outbox_unprocessed
            ON outbox_events (group_id, id)
            WHERE processed_at IS NULL
        ');
    }

    public function down(): void
    {
        Schema::dropIfExists('outbox_events');
    }
};
