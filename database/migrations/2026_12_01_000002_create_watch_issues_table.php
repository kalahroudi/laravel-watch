<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('watch_issues', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('number')->unique();
            $table->string('type', 24)->index();
            $table->string('fingerprint', 40)->unique();
            $table->string('title');
            $table->string('status', 16)->default('open')->index();
            $table->string('priority', 16)->default('medium');
            $table->string('assignee')->nullable();
            $table->unsignedBigInteger('first_seen_at');
            $table->unsignedBigInteger('last_seen_at');
            $table->unsignedInteger('occurrences')->default(1);
            $table->unsignedInteger('users')->default(0);
            $table->string('last_trace_id', 26)->nullable();
            $table->json('ai_analysis')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('watch_issues');
    }
};
