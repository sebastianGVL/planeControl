<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gateway_calls', function (Blueprint $table) {
            $table->id();
            $table->string('charger_external_id');
            $table->integer('amperes');
            $table->boolean('await_ack')->default(false);
            $table->float('at');
            $table->timestamps();
        });

        Schema::create('gateway_failures', function (Blueprint $table) {
            $table->string('charger_external_id')->primary();
            $table->string('message');
            $table->float('until')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gateway_calls');
        Schema::dropIfExists('gateway_failures');
    }
};
