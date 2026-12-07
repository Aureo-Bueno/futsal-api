<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('projection_checkpoints', function (Blueprint $table): void {
            $table->string('projection')->primary();
            $table->bigInteger('position');
            $table->string('status');
            $table->timestampTz('rebuilt_at')->nullable();
            $table->timestampTz('updated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('projection_checkpoints');
    }
};
