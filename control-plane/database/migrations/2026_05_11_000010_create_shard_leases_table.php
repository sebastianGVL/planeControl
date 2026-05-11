<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('shard_leases', function (Blueprint $table) {
            $table->integer('shard_id')->primary();
            $table->string('owner_pod')->nullable();
            $table->timestampTz('expires_at')->nullable();
            $table->timestampTz('renewed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shard_leases');
    }
};
