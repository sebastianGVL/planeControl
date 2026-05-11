<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('groups', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->integer('max_amperes');
            $table->timestamps();
        });
        \Illuminate\Support\Facades\DB::statement('ALTER TABLE groups ADD CONSTRAINT groups_max_amperes_positive CHECK (max_amperes > 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('groups');
    }
};
