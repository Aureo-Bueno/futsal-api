<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('outbox_events', function (Blueprint $table): void {
            $table->timestampTz('locked_at')->nullable();
            $table->string('locked_by')->nullable();
            $table->index(['status', 'locked_at']);
        });
    }

    public function down(): void
    {
        Schema::table('outbox_events', function (Blueprint $table): void {
            $table->dropIndex(['status', 'locked_at']);
            $table->dropColumn(['locked_at', 'locked_by']);
        });
    }
};
