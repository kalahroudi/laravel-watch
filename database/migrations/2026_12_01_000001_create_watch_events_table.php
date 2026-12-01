<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('watch_events', function (Blueprint $table): void {
            $table->id();
            $table->string('trace_id', 26)->nullable()->index();
            $table->string('type', 24)->index();
            $table->string('name');
            $table->string('group_hash', 40)->index();
            $table->string('status', 32)->nullable();
            $table->float('duration_ms')->nullable();
            $table->float('offset_ms')->nullable();
            $table->string('user_id', 64)->nullable()->index();
            $table->string('server', 64);
            $table->string('deploy', 64)->nullable();
            $table->json('payload');
            $table->unsignedBigInteger('occurred_at')->index();
            $table->index(['type', 'occurred_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('watch_events');
    }
};
