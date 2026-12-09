<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Language versions of a page (ADR 22). Pages get the language of their own
 * tree (existing pages get laravel-page-builder.default_locale) and slugs
 * become unique per language; revisions record the language they publish
 * (null for the page's own language); lpb_page_locales holds the other
 * languages and their translations.
 */
return new class extends Migration {
    public function getConnection(): ?string {
        return config('laravel-page-builder.connections.sql') ?: parent::getConnection();
    }

    public function up(): void {
        // Normalized like every lookup: pt_BR and pt-br are stored as pt-BR
        $default = \Andmarruda\Lpb\Locales\Locale::default();

        Schema::table('lpb_pages', function (Blueprint $table) use ($default) {
            $table->string('locale', 35)->default($default)->after('slug');
        });
        Schema::table('lpb_pages', function (Blueprint $table) {
            $table->dropUnique('uq_pages_slug');
            $table->unique(['locale', 'slug'], 'uq_pages_locale_slug');
        });

        Schema::table('lpb_revisions', function (Blueprint $table) {
            $table->string('locale', 35)->nullable()->after('revisionable_id');
        });

        Schema::create('lpb_page_locales', function (Blueprint $table) {
            $table->id();
            $table->uuid('page_id');
            $table->string('locale', 35);
            $table->string('slug');
            $table->string('title')->nullable();
            $table->json('seo')->nullable();
            $table->string('missing_policy', 16)->default('fallback');
            $table->enum('status', ['draft', 'published'])->default('draft');
            // No foreign key: revisions are pruned (ADR 08)
            $table->char('published_revision_id', 26)->nullable();
            $table->unsignedInteger('published_tree_version')->nullable();
            $table->unsignedInteger('published_translations_version')->nullable();
            // A list of {key, value, source}; keys are "<node id>:<json pointer>"
            $table->json('translations')->nullable();
            $table->unsignedInteger('translations_version')->default(0);
            $table->timestamps();

            $table->unique(['page_id', 'locale'], 'uq_page_locales_page_locale');
            $table->unique(['locale', 'slug'], 'uq_page_locales_locale_slug');
            $table->foreign('page_id', 'fk_page_locales_page')
                  ->references('id')->on('lpb_pages')
                  ->onDelete('cascade');
        });
    }

    public function down(): void {
        Schema::dropIfExists('lpb_page_locales');

        Schema::table('lpb_revisions', function (Blueprint $table) {
            $table->dropColumn('locale');
        });

        Schema::table('lpb_pages', function (Blueprint $table) {
            $table->dropUnique('uq_pages_locale_slug');
            $table->unique('slug', 'uq_pages_slug');
        });
        Schema::table('lpb_pages', function (Blueprint $table) {
            $table->dropColumn('locale');
        });
    }
};
