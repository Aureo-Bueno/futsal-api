<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inbox_events', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->uuid('event_id')->unique();
            $table->string('event_type');
            $table->jsonb('envelope');
            $table->timestampTz('received_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inbox_events');
    }
};
