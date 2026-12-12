<?php

namespace Andmarruda\Lpb\Tests\Feature\Sql;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * SQL migrations roll back and re-apply cleanly
 *
 * Runs outside RefreshDatabase and leaves the schema migrated, so the
 * other test classes are unaffected.
 */
class MigrationsTest extends TestCase
{
    private const TABLES = [
        'lpb_global_settings',
        'lpb_templates',
        'lpb_pages',
        'lpb_metatags',
        'lpb_blocks',
        'lpb_widget_instances',
        'lpb_menus',
        'lpb_menu_items',
        'lpb_media',
        'lpb_media_files',
        'lpb_media_parts',
        'lpb_revisions',
        'lpb_live_sessions',
        'lpb_live_ops',
        'lpb_page_locales',
    ];

    /**
     * Test every package table is dropped on reset and recreated on migrate
     */
    public function test_migrations_reset_and_reapply(): void
    {
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        foreach (self::TABLES as $table) {
            $this->assertTrue(Schema::hasTable($table), "{$table} was not created");
        }

        $this->artisan('migrate:reset', ['--force' => true])->assertSuccessful();
        foreach (self::TABLES as $table) {
            $this->assertFalse(Schema::hasTable($table), "{$table} was not dropped");
        }

        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        foreach (self::TABLES as $table) {
            $this->assertTrue(Schema::hasTable($table), "{$table} was not recreated");
        }
    }

    /**
     * Test pages that existed before ADR 22 get the default locale, and slugs
     * become unique per language
     */
    public function test_existing_pages_get_the_default_locale(): void
    {
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        // Block anchors (ADR 28) came after
        $this->artisan('migrate:rollback', ['--force' => true, '--step' => 2])->assertSuccessful();
        $this->assertFalse(Schema::hasColumn('lpb_blocks', 'anchor'));
        $this->assertFalse(Schema::hasTable('lpb_page_locales'));

        $id = '9b2f6c1e-4d3a-4f5b-8c7d-000000000022';
        DB::table('lpb_pages')->insert(['id' => $id, 'title' => 'Home', 'slug' => 'home-before-locales', 'status' => 'draft', 'tree_version' => 0]);
        try {
            $this->artisan('migrate', ['--force' => true])->assertSuccessful();
            $this->assertTrue(Schema::hasColumn('lpb_blocks', 'anchor'));
            $this->assertSame(config('laravel-page-builder.default_locale'), DB::table('lpb_pages')->where('id', $id)->value('locale'));

            DB::table('lpb_pages')->insert(['id' => '9b2f6c1e-4d3a-4f5b-8c7d-000000000023', 'title' => 'Início', 'slug' => 'home-before-locales', 'locale' => 'pt-BR', 'status' => 'draft', 'tree_version' => 0]);
            $this->assertSame(2, DB::table('lpb_pages')->where('slug', 'home-before-locales')->count());
        } finally {
            DB::table('lpb_pages')->where('slug', 'home-before-locales')->delete();
        }
    }
}
