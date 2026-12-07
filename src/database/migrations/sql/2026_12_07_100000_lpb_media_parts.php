<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Named derived files of media records, such as the layers of a scene SVG
 * (ADR 18). contents holds base64 data for the "database" disk only.
 */
return new class extends Migration {
    public function getConnection(): ?string {
        return config('laravel-page-builder.connections.sql') ?: parent::getConnection();
    }

    public function up(): void {
        Schema::create('lpb_media_parts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('media_id');
            $table->string('name', 40);
            $table->string('path');
            $table->string('mime_type');
            $table->unsignedBigInteger('size');
            $table->json('meta')->nullable();
            $table->longText('contents')->nullable();
            $table->timestamps();

            $table->unique(['media_id', 'name'], 'uq_media_parts_name');
            $table->foreign('media_id', 'fk_media_parts_media')
                  ->references('id')->on('lpb_media')
                  ->onDelete('cascade');
        });
    }

    public function down(): void {
        Schema::dropIfExists('lpb_media_parts');
    }
};
