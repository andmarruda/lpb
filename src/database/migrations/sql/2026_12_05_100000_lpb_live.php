<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Live build sessions and their operations (ADR 16).
 */
return new class extends Migration {
    public function getConnection(): ?string {
        return config('laravel-page-builder.connections.sql') ?: parent::getConnection();
    }

    public function up(): void {
        // No foreign key to pages: recordings outlive the page they built
        Schema::create('lpb_live_sessions', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->string('page_id');
            $table->string('started_by')->nullable();
            $table->json('starting_tree');
            $table->json('last_tree');
            $table->unsignedInteger('last_seq')->default(0);
            $table->timestamp('ended_at')->nullable();
            $table->timestamps();

            $table->index(['page_id', 'ended_at'], 'idx_live_sessions_page');
            $table->index('updated_at', 'idx_live_sessions_updated');
        });

        Schema::create('lpb_live_ops', function (Blueprint $table) {
            $table->id();
            $table->char('session_id', 26);
            $table->unsignedInteger('seq');
            $table->json('op');
            $table->timestamp('created_at')->nullable();

            $table->unique(['session_id', 'seq'], 'uq_live_ops_seq');
        });
    }

    public function down(): void {
        Schema::dropIfExists('lpb_live_ops');
        Schema::dropIfExists('lpb_live_sessions');
    }
};
