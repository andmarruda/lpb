<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A block's anchor (ADR 28): the element id that in-page links (#contato)
 * point at. Null for a block without one.
 */
return new class extends Migration {
    public function getConnection(): ?string {
        return config('laravel-page-builder.connections.sql') ?: parent::getConnection();
    }

    public function up(): void {
        Schema::table('lpb_blocks', function (Blueprint $table) {
            $table->string('anchor', 100)->nullable()->after('type');
        });
    }

    public function down(): void {
        Schema::table('lpb_blocks', function (Blueprint $table) {
            $table->dropColumn('anchor');
        });
    }
};
