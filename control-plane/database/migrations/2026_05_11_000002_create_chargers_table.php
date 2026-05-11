<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('chargers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('group_id');
            $table->string('name');
            $table->string('external_id')->unique();
            $table->integer('hardware_max_amperes');
            $table->boolean('confirmation_required')->default(false);
            $table->timestamps();

            $table->foreign('group_id')->references('id')->on('groups')->cascadeOnDelete();
            $table->index('group_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chargers');
    }
};
