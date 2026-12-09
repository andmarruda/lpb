<?php

namespace Andmarruda\Lpb\Tests\Feature\Concerns;

use Andmarruda\Lpb\Contracts\PageLocaleRepositoryInterface;
use Andmarruda\Lpb\Contracts\PageRepositoryInterface;
use Andmarruda\Lpb\Exceptions\PagePackageException;
use Andmarruda\Lpb\Facades\Lpb;
use Andmarruda\Lpb\Media\MediaStorage;
use Andmarruda\Lpb\Packages\ExportOptions;
use Andmarruda\Lpb\Packages\ImportOptions;
use Andmarruda\Lpb\Packages\PackageLayout;
use Andmarruda\Lpb\Packages\PackageFile;
use Andmarruda\Lpb\Packages\PackageReader;
use Andmarruda\Lpb\Packages\PagePackages;
use Andmarruda\Lpb\Support\Ulid;
use Andmarruda\Lpb\Tests\Fixtures\Widgets\Promo;
use Andmarruda\Lpb\Widgets\WidgetRegistry;
use Andmarruda\Lpb\Webhooks\SendWebhook;
use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\Bus;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\After;

/**
 * Language versions of a page (ADR 22), shared by every driver. The using
 * class prepares the database and registers the fixture widgets.
 */
trait LocalesScenario
{
    /** A 1x1 PNG */
    private static string $localePng = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    private string $block;
    private string $promo;

    /** @var string[] */
    private array $localePackages = [];

    #[After]
    protected function removeLocalePackages(): void
    {
        foreach ($this->localePackages as $path) {
            PackageFile::at($path)->delete();
        }
    }

    private function localeEditor(): void
    {
        app(WidgetRegistry::class)->register(Promo::class);
        Gate::define('lpb.edit', fn ($user = null) => $user !== null);
        Gate::define('lpb.publish', fn ($user = null) => $user !== null);
        $this->actingAs(new GenericUser(['id' => 7]));
    }

    private function promoConfig(array $override = []): array
    {
        return array_replace([
            'title' => 'Atendimento rápido',
            'body' => '<p>Chegamos em minutos</p>',
            'tags' => ['urgente', 'casa'],
            'cta' => ['url' => '/contato', 'label' => 'Fale conosco'],
            'items' => [['label' => 'Elétrica'], ['label' => 'Hidráulica']],
            'code' => 'PROMO10',
            'icon' => 'bolt',
            'size' => 'lg',
        ], $override);
    }

    /**
     * A page in pt-BR with one promo widget; returns its id.
     */
    private function localePage(array $config = [], string $slug = 'servicos'): string
    {
        $page = $this->postJson('/lpb/api/editor/pages', ['title' => 'Serviços', 'slug' => $slug, 'locale' => 'pt-br'])->assertCreated()->json();
        [$this->block, $this->promo] = [Ulid::generate(), Ulid::generate()];
        $this->putJson("/lpb/api/editor/pages/{$page['id']}/tree", ['expected_version' => 0, 'tree' => ['blocks' => [[
            'id' => $this->block, 'type' => 'flex', 'styles' => [], 'children' => [],
            'widgets' => [['id' => $this->promo, 'widget' => 'promo', 'schema_version' => 1, 'config' => $this->promoConfig($config), 'styles' => []]],
        ]]]])->assertOk();
        return (string) $page['id'];
    }

    private function key(string $path): string
    {
        return "{$this->promo}:{$path}";
    }

    private function translate(string $page, string $locale, array $set, int $version, array $unset = []): TestResponse
    {
        return $this->patchJson("/lpb/api/editor/pages/{$page}/locales/{$locale}/translations", ['expected_version' => $version, 'set' => $set, 'unset' => $unset]);
    }

    /**
     * Every translatable text of the promo, in English.
     */
    private function english(): array
    {
        return [
            $this->key('/title') => 'Fast service',
            $this->key('/body') => '<p>We arrive in minutes</p>',
            $this->key('/tags/0') => 'urgent',
            $this->key('/tags/1') => 'home',
            $this->key('/cta/label') => 'Contact us',
            $this->key('/items/0/label') => 'Electrical',
            $this->key('/items/1/label') => 'Plumbing',
        ];
    }

    private function promoOf(array $payload): array
    {
        return $payload['blocks'][0]['widgets'][0]['config'];
    }

    /**
     * Test language versions are created, listed, updated and deleted, with slugs unique per language
     */
    public function test_locale_rows_and_slugs(): void
    {
        $this->localeEditor();
        $page = $this->localePage();
        $this->assertSame('pt-BR', $this->getJson("/lpb/api/editor/pages/{$page}")->json('locale'));

        $created = $this->putJson("/lpb/api/editor/pages/{$page}/locales/en", ['slug' => 'services', 'title' => 'Services', 'seo' => ['description' => 'Fast help']])
            ->assertCreated()->json();
        $this->assertSame(['en', 'services', 'Services', ['description' => 'Fast help'], 'ltr', 'fallback', 'draft', 0, false, true], [
            $created['locale'], $created['slug'], $created['title'], $created['seo'], $created['dir'], $created['missing_policy'],
            $created['status'], $created['translations_version'], $created['layout_changed'], $created['has_unpublished_changes'],
        ]);
        // Updates count as a change to the version
        $this->putJson("/lpb/api/editor/pages/{$page}/locales/EN", ['title' => 'Our services'])->assertOk()->assertJsonPath('translations_version', 1)->assertJsonPath('slug', 'services');

        $this->putJson("/lpb/api/editor/pages/{$page}/locales/pt-BR", ['slug' => 'outro'])->assertStatus(422);
        $this->putJson("/lpb/api/editor/pages/{$page}/locales/es", ['title' => 'Servicios'])->assertStatus(422);
        $this->putJson("/lpb/api/editor/pages/{$page}/locales/not_a_locale!", ['slug' => 'x'])->assertStatus(422);

        // The same slug in another language is free; in the same language it is taken
        $other = $this->postJson('/lpb/api/editor/pages', ['title' => 'Services', 'slug' => 'servicos', 'locale' => 'en'])->assertCreated()->json('id');
        $this->postJson('/lpb/api/editor/pages', ['title' => 'Copy', 'slug' => 'services', 'locale' => 'en'])->assertStatus(422);
        $this->postJson('/lpb/api/editor/pages', ['title' => 'Copy', 'slug' => 'servicos', 'locale' => 'pt-BR'])->assertStatus(422);
        $this->putJson("/lpb/api/editor/pages/{$other}/locales/fr", ['slug' => 'services'])->assertCreated();
        $this->putJson("/lpb/api/editor/pages/{$other}/locales/pt-BR", ['slug' => 'servicos'])->assertStatus(422);
        $this->patchJson("/lpb/api/editor/pages/{$other}", ['slug' => 'services'])->assertStatus(422);
        // Making a language the page's own needs its version gone first
        $this->patchJson("/lpb/api/editor/pages/{$other}", ['locale' => 'fr'])->assertStatus(422);

        $this->putJson("/lpb/api/editor/pages/{$page}/locales/ar", ['slug' => 'khadamat'])->assertCreated()->assertJsonPath('dir', 'rtl');
        $this->assertSame(['ar', 'en'], array_column($this->getJson("/lpb/api/editor/pages/{$page}/locales")->assertOk()->json('data'), 'locale'));
        $this->assertSame(['ar', 'en'], array_column($this->getJson("/lpb/api/editor/pages/{$page}")->json('locales'), 'locale'));

        $this->deleteJson("/lpb/api/editor/pages/{$page}/locales/ar")->assertNoContent();
        $this->deleteJson("/lpb/api/editor/pages/{$page}/locales/ar")->assertNotFound();
        $this->getJson("/lpb/api/editor/pages/{$page}/locales/ar")->assertNotFound();
    }

    /**
     * Test only marked fields are accepted, values are checked against the schema and versions guard concurrent saves
     */
    public function test_translations_are_validated(): void
    {
        $this->localeEditor();
        $page = $this->localePage();
        $this->putJson("/lpb/api/editor/pages/{$page}/locales/en", ['slug' => 'services'])->assertCreated();

        $this->translate($page, 'en', [$this->key('/title') => 'Fast service', strtolower($this->promo) . ':/tags/0' => 'urgent'], 0)
            ->assertOk()
            ->assertJsonPath('translations_version', 1)
            ->assertJsonPath('translations.' . $this->key('/tags/0'), 'urgent');

        $refused = $this->translate($page, 'en', [
            $this->key('/code') => 'X',
            $this->key('/icon') => 'star',
            $this->key('/size') => 'sm',
            $this->key('/cta/url') => '/contact',
            Ulid::generate() . ':/title' => 'Nobody',
            'no-pointer' => 'x',
            $this->key('/title') => str_repeat('a', 41),
            $this->key('/body') => ['not' => 'text'],
        ], 1)->assertStatus(422)->json('errors');
        $this->assertCount(8, $refused);
        $this->assertSame('/set/' . str_replace('/', '~1', $this->key('/code')), $refused[0]['path']);
        $this->assertStringContainsString('not a translatable field', $refused[0]['message']);

        // A stale version is refused with the current one
        $this->translate($page, 'en', [$this->key('/body') => '<p>Hi</p>'], 0)->assertStatus(409)->assertJsonPath('current_version', 1);

        $this->translate($page, 'en', [$this->key('/body') => '<p>Hi</p>'], 1, [$this->key('/title')])->assertOk();
        $translations = $this->getJson("/lpb/api/editor/pages/{$page}/locales/en/translations")->assertOk()->json();
        $this->assertSame(2, $translations['translations_version']);
        $this->assertEqualsCanonicalizing([$this->key('/tags/0'), $this->key('/body')], array_keys($translations['translations']));

        // The page's own language and a missing version have no translations
        $this->getJson("/lpb/api/editor/pages/{$page}/locales/pt-BR/translations")->assertStatus(422);
        $this->getJson("/lpb/api/editor/pages/{$page}/locales/de/translations")->assertNotFound();
    }

    /**
     * Test a media field marked translatable takes a media id
     */
    public function test_media_translation(): void
    {
        Storage::fake('public');
        $this->localeEditor();
        $storage = app(MediaStorage::class);
        [$pt, $en] = [
            $storage->upload(UploadedFile::fake()->createWithContent('pt.png', base64_decode(self::$localePng))),
            $storage->upload(UploadedFile::fake()->createWithContent('en.png', base64_decode(self::$localePng))),
        ];
        $page = $this->localePage(['banner' => ['$media' => $pt['id']]]);
        $this->putJson("/lpb/api/editor/pages/{$page}/locales/en", ['slug' => 'services'])->assertCreated();

        $this->translate($page, 'en', [$this->key('/banner') => ['url' => 'x']], 0)->assertStatus(422);
        $this->translate($page, 'en', [$this->key('/banner') => $en['id']], 0)->assertOk()
            ->assertJsonPath('translations.' . $this->key('/banner'), ['$media' => $en['id']]);

        $this->postJson("/lpb/api/editor/pages/{$page}/publish")->assertOk();
        $this->postJson("/lpb/api/editor/pages/{$page}/locales/en/publish")->assertOk();
        $this->assertSame($en['id'], $this->promoOf($this->getJson('/lpb/api/pages/services?locale=en')->assertOk()->json())['banner']['id']);
        $this->assertSame($pt['id'], $this->promoOf($this->getJson('/lpb/api/pages/servicos')->assertOk()->json())['banner']['id']);
    }

    /**
     * Test the report tells missing, stale and ok fields apart and lists orphans and unmarked strings
     */
    public function test_report(): void
    {
        $this->localeEditor();
        $page = $this->localePage();
        $this->putJson("/lpb/api/editor/pages/{$page}/locales/en", ['slug' => 'services'])->assertCreated();
        $this->translate($page, 'en', [$this->key('/title') => 'Fast service', $this->key('/tags/0') => 'urgent'], 0)->assertOk();

        $report = $this->getJson("/lpb/api/editor/pages/{$page}/locales/en/report")->assertOk()->json();
        $this->assertSame(['missing' => 5, 'stale' => 0, 'ok' => 2], $report['summary']);
        $fields = array_column($report['fields'], null, 'key');
        $this->assertSame([$this->key('/title'), $this->key('/body'), $this->key('/tags/0'), $this->key('/tags/1'), $this->key('/cta/label'), $this->key('/items/0/label'), $this->key('/items/1/label')], array_keys($fields));
        $this->assertSame(['ok', 'Fast service'], [$fields[$this->key('/title')]['state'], $fields[$this->key('/title')]['value']]);
        $this->assertArrayNotHasKey('source', $fields[$this->key('/title')]);
        $this->assertSame(['missing', '<p>Chegamos em minutos</p>', 'promo', '/body'], [$fields[$this->key('/body')]['state'], $fields[$this->key('/body')]['source'], $fields[$this->key('/body')]['widget'], $fields[$this->key('/body')]['path']]);
        $this->assertSame([$this->key('/code')], array_column($report['warnings'], 'key'));
        $this->assertSame([], $report['orphans']);

        // The default text changes: the translation is kept and flagged stale
        $this->patchJson("/lpb/api/editor/pages/{$page}/tree", ['expected_version' => 1, 'ops' => [
            ['op' => 'set', 'id' => $this->promo, 'path' => '/title', 'value' => 'Atendimento 24h'],
            ['op' => 'unset', 'id' => $this->promo, 'path' => '/tags/0'],
        ]])->assertOk();
        $report = $this->getJson("/lpb/api/editor/pages/{$page}/locales/en/report")->json();
        $fields = array_column($report['fields'], null, 'key');
        $this->assertSame(['stale', 'Atendimento 24h', 'Fast service'], [$fields[$this->key('/title')]['state'], $fields[$this->key('/title')]['source'], $fields[$this->key('/title')]['value']]);
        // /tags/0 now points at "casa", translated from "urgente": stale as well
        $this->assertSame('stale', $fields[$this->key('/tags/0')]['state']);
        $this->assertArrayNotHasKey($this->key('/tags/1'), $fields);
        $this->assertSame(['missing' => 4, 'stale' => 2, 'ok' => 0], $report['summary']);

        // Translating again makes it current
        $this->translate($page, 'en', [$this->key('/title') => '24h service'], 1)->assertOk();
        $this->assertSame('ok', array_column($this->getJson("/lpb/api/editor/pages/{$page}/locales/en/report")->json('fields'), 'state', 'key')[$this->key('/title')]);

        // A removed widget leaves orphans
        $this->patchJson("/lpb/api/editor/pages/{$page}/tree", ['expected_version' => 2, 'ops' => [['op' => 'remove', 'id' => $this->promo]]])->assertOk();
        $report = $this->getJson("/lpb/api/editor/pages/{$page}/locales/en/report")->json();
        $this->assertSame([], $report['fields']);
        $this->assertEqualsCanonicalizing([$this->key('/title'), $this->key('/tags/0')], $report['orphans']);
    }

    /**
     * Test each language publishes its own snapshot, is delivered by its slug and links to the others
     */
    public function test_publish_and_deliver_languages(): void
    {
        $this->localeEditor();
        $page = $this->localePage();
        $this->putJson("/lpb/api/editor/pages/{$page}/locales/en", ['slug' => 'services', 'title' => 'Services', 'seo' => ['description' => 'Fast help']])->assertCreated();
        $english = $this->english();
        unset($english[$this->key('/body')]);
        $this->translate($page, 'en', $english, 0)->assertOk();

        $this->postJson("/lpb/api/editor/pages/{$page}/publish")->assertOk()->assertJsonPath('locales.0.status', 'draft');
        $published = $this->postJson("/lpb/api/editor/pages/{$page}/locales/en/publish")->assertOk()->json();
        $this->assertSame(['published', false, false], [$published['status'], $published['layout_changed'], $published['has_unpublished_changes']]);
        $this->assertSame($published['revision_id'], $published['published_revision_id']);

        $payload = $this->getJson('/lpb/api/pages/services?locale=en')->assertOk()->json();
        $this->assertSame(['en', 'ltr', 'services', 'Services', ['description' => 'Fast help']], [$payload['locale'], $payload['dir'], $payload['page']['slug'], $payload['page']['title'], $payload['page']['seo']]);
        $promo = $this->promoOf($payload);
        $this->assertSame(['Fast service', ['urgent', 'home'], 'Contact us', '/contato', ['Electrical', 'Plumbing'], 'PROMO10'], [
            $promo['title'], $promo['tags'], $promo['cta']['label'], $promo['cta']['url'], array_column($promo['items'], 'label'), $promo['code'],
        ]);
        // Missing translations fall back to the default text
        $this->assertSame('<p>Chegamos em minutos</p>', $promo['body']);
        $this->assertSame([
            ['locale' => 'pt-BR', 'url' => url('/servicos')],
            ['locale' => 'en', 'url' => url('/en/services')],
            ['locale' => 'x-default', 'url' => url('/servicos')],
        ], $payload['alternates']);

        $own = $this->getJson('/lpb/api/pages/servicos')->assertOk()->json();
        $this->assertSame(['pt-BR', 'Atendimento rápido'], [$own['locale'], $this->promoOf($own)['title']]);
        $this->assertSame($payload['alternates'], $own['alternates']);
        $this->getJson('/lpb/api/pages/servicos?locale=pt-BR')->assertOk()->assertJsonPath('page.slug', 'servicos');
        $this->getJson('/lpb/api/pages/services')->assertNotFound();
        $this->getJson('/lpb/api/pages/services?locale=fr')->assertNotFound();
        $this->getJson('/lpb/api/pages/services?locale=bad!')->assertNotFound();
        $this->assertSame('Fast service', $this->promoOf(Lpb::delivery()->find('services', 'en'))['title']);

        // The host decides the URLs
        Lpb::resolveLocaleUrlUsing(fn (array $record, string $locale, string $slug) => "https://{$locale}.example.com/{$slug}");
        $this->assertSame('https://en.example.com/services', Lpb::delivery()->find('services', 'en')['alternates'][1]['url']);

        // Editing the layout does not touch the published language
        $this->patchJson("/lpb/api/editor/pages/{$page}/tree", ['expected_version' => 1, 'ops' => [
            ['op' => 'set', 'id' => $this->promo, 'path' => '/code', 'value' => 'PROMO20'],
        ]])->assertOk();
        $state = $this->getJson("/lpb/api/editor/pages/{$page}/locales/en")->json();
        $this->assertSame([true, true], [$state['layout_changed'], $state['has_unpublished_changes']]);
        $this->postJson("/lpb/api/editor/pages/{$page}/publish")->assertOk()->assertJsonPath('locales.0.layout_changed', true);
        $this->assertSame('PROMO20', $this->promoOf($this->getJson('/lpb/api/pages/servicos')->json())['code']);
        $this->assertSame('PROMO10', $this->promoOf($this->getJson('/lpb/api/pages/services?locale=en')->json())['code']);

        $this->postJson("/lpb/api/editor/pages/{$page}/locales/en/publish")->assertOk()->assertJsonPath('layout_changed', false);
        $this->assertSame('PROMO20', $this->promoOf($this->getJson('/lpb/api/pages/services?locale=en')->json())['code']);

        // Revisions record their language; the page's own rollback refuses a translation
        $revisions = $this->getJson("/lpb/api/editor/pages/{$page}/revisions")->assertOk()->json('data');
        $this->assertContains('en', array_column($revisions, 'locale'));
        $this->assertContains(null, array_column($revisions, 'locale'));
        $enRevision = collect($revisions)->firstWhere('locale', 'en')['id'];
        $this->postJson("/lpb/api/editor/pages/{$page}/rollback/{$enRevision}")->assertStatus(422);
        $this->postJson("/lpb/api/editor/pages/{$page}/restore/{$enRevision}", ['expected_version' => 2])->assertStatus(422);

        // Unpublishing a language stops serving it and removes it from the alternates
        $this->postJson("/lpb/api/editor/pages/{$page}/locales/en/unpublish")->assertOk()->assertJsonPath('status', 'draft');
        $this->postJson("/lpb/api/editor/pages/{$page}/locales/en/unpublish")->assertStatus(409);
        $this->getJson('/lpb/api/pages/services?locale=en')->assertNotFound();
        $this->assertSame([], $this->getJson('/lpb/api/pages/servicos')->json('alternates'));
    }

    /**
     * Test the block policy refuses to publish a language with missing translations
     */
    public function test_block_policy(): void
    {
        $this->localeEditor();
        $page = $this->localePage();
        $this->putJson("/lpb/api/editor/pages/{$page}/locales/en", ['slug' => 'services', 'missing_policy' => 'block'])->assertCreated();
        $this->putJson("/lpb/api/editor/pages/{$page}/locales/en", ['missing_policy' => 'strict'])->assertStatus(422);
        $this->translate($page, 'en', [$this->key('/title') => 'Fast service'], 0)->assertOk();

        $missing = $this->postJson("/lpb/api/editor/pages/{$page}/locales/en/publish")->assertStatus(409)->json('missing');
        $this->assertCount(6, $missing);
        $this->assertNotContains($this->key('/title'), $missing);
        $this->getJson('/lpb/api/pages/services?locale=en')->assertNotFound();

        $this->translate($page, 'en', $this->english(), 1)->assertOk();
        $this->postJson("/lpb/api/editor/pages/{$page}/locales/en/publish")->assertOk();
        $this->getJson('/lpb/api/pages/services?locale=en')->assertOk();
    }

    /**
     * Test a tree patch changes the layout and its translations in one request
     */
    public function test_tree_patch_translate(): void
    {
        $this->localeEditor();
        $page = $this->localePage();
        $this->putJson("/lpb/api/editor/pages/{$page}/locales/en", ['slug' => 'services'])->assertCreated();
        $text = Ulid::generate();

        $response = $this->patchJson("/lpb/api/editor/pages/{$page}/tree", ['expected_version' => 1, 'ops' => [
            ['op' => 'insert', 'parent' => $this->block, 'after' => $this->promo, 'node' => [
                'id' => $text, 'widget' => 'promo', 'schema_version' => 1, 'config' => ['title' => 'Novo'], 'styles' => [],
            ]],
            ['op' => 'translate', 'locale' => 'en', 'id' => $text, 'path' => '/title', 'value' => 'New'],
            ['op' => 'translate', 'locale' => 'en', 'id' => $this->promo, 'path' => '/title', 'value' => 'Fast service'],
        ]])->assertOk()->json();
        $this->assertSame(['tree_version' => 2, 'changed' => [$text], 'translations' => ['en' => 1]], $response);
        $this->assertSame(['New', 'Fast service'], [
            $this->getJson("/lpb/api/editor/pages/{$page}/locales/en/translations")->json('translations')["{$text}:/title"],
            $this->getJson("/lpb/api/editor/pages/{$page}/locales/en/translations")->json('translations')[$this->key('/title')],
        ]);

        // Translations only: the tree and its version stay as they are; null removes one
        $this->patchJson("/lpb/api/editor/pages/{$page}/tree", ['expected_version' => 2, 'ops' => [
            ['op' => 'translate', 'locale' => 'en', 'id' => $text, 'path' => '/title', 'value' => null],
        ]])->assertOk()->assertExactJson(['tree_version' => 2, 'changed' => [], 'translations' => ['en' => 2]]);
        $this->assertArrayNotHasKey("{$text}:/title", $this->getJson("/lpb/api/editor/pages/{$page}/locales/en/translations")->json('translations'));

        // A refused translation stops the whole patch before anything is saved
        $errors = $this->patchJson("/lpb/api/editor/pages/{$page}/tree", ['expected_version' => 2, 'ops' => [
            ['op' => 'set', 'id' => $this->promo, 'path' => '/code', 'value' => 'NEW'],
            ['op' => 'translate', 'locale' => 'en', 'id' => $this->promo, 'path' => '/code', 'value' => 'X'],
        ]])->assertStatus(422)->json('errors');
        $this->assertSame('/ops/1', $errors[0]['path']);
        $this->patchJson("/lpb/api/editor/pages/{$page}/tree", ['expected_version' => 2, 'ops' => [
            ['op' => 'translate', 'locale' => 'de', 'id' => $this->promo, 'path' => '/title', 'value' => 'Schnell'],
        ]])->assertStatus(422)->assertJsonPath('errors.0.path', '/ops/0');
        $this->patchJson("/lpb/api/editor/pages/{$page}/tree", ['expected_version' => 2, 'ops' => [
            ['op' => 'translate', 'locale' => 'en', 'id' => $this->block, 'path' => '/title', 'value' => 'x'],
        ]])->assertStatus(422)->assertJsonPath('errors.0.path', '/ops/0');
        $this->assertSame(2, $this->getJson("/lpb/api/editor/pages/{$page}")->json('tree_version'));
        $this->assertSame('PROMO10', $this->getJson("/lpb/api/editor/pages/{$page}")->json('tree.blocks.0.widgets.0.config.code'));
    }

    /**
     * Test the page shell renders lang, dir and hreflang links, and previews show a language
     */
    public function test_shell_and_preview(): void
    {
        $this->localeEditor();
        $page = $this->localePage();
        $this->putJson("/lpb/api/editor/pages/{$page}/locales/ar", ['slug' => 'khadamat'])->assertCreated();
        $this->translate($page, 'ar', [$this->key('/title') => 'خدمة سريعة'], 0)->assertOk();
        $this->postJson("/lpb/api/editor/pages/{$page}/publish")->assertOk();
        $this->postJson("/lpb/api/editor/pages/{$page}/locales/ar/publish")->assertOk();

        $html = Lpb::view('khadamat', 'ar')->getContent();
        $this->assertStringContainsString('<html lang="ar" dir="rtl">', $html);
        $this->assertStringContainsString('<link rel="alternate" hreflang="pt-BR" href="' . url('/servicos') . '">', $html);
        $this->assertStringContainsString('<link rel="alternate" hreflang="ar" href="' . url('/ar/khadamat') . '">', $html);
        $this->assertStringContainsString('<link rel="alternate" hreflang="x-default" href="' . url('/servicos') . '">', $html);
        $this->assertStringContainsString('<html lang="pt-BR" dir="ltr">', Lpb::view('servicos')->getContent());

        $url = $this->postJson("/lpb/api/editor/pages/{$page}/preview-token", ['locale' => 'ar'])->assertOk()->json('url');
        $preview = $this->getJson($url)->assertOk()->json();
        $this->assertSame(['ar', 'rtl', 'خدمة سريعة', 'khadamat'], [$preview['locale'], $preview['dir'], $this->promoOf($preview)['title'], $preview['page']['slug']]);
        $this->assertSame('pt-BR', $this->getJson($this->postJson("/lpb/api/editor/pages/{$page}/preview-token")->json('url'))->json('locale'));
        $this->postJson("/lpb/api/editor/pages/{$page}/preview-token", ['locale' => 'de'])->assertNotFound();
    }

    /**
     * Test archiving withdraws every language and deleting the page removes them
     */
    public function test_archive_and_delete(): void
    {
        $this->localeEditor();
        $page = $this->localePage();
        $this->putJson("/lpb/api/editor/pages/{$page}/locales/en", ['slug' => 'services'])->assertCreated();
        $this->postJson("/lpb/api/editor/pages/{$page}/publish")->assertOk();
        $this->postJson("/lpb/api/editor/pages/{$page}/locales/en/publish")->assertOk();
        $this->getJson('/lpb/api/pages/services?locale=en')->assertOk();

        $this->postJson("/lpb/api/editor/pages/{$page}/archive")->assertOk()->assertJsonPath('locales.0.status', 'draft');
        $this->getJson('/lpb/api/pages/services?locale=en')->assertNotFound();
        $this->postJson("/lpb/api/editor/pages/{$page}/locales/en/publish")->assertStatus(409);

        $this->postJson("/lpb/api/editor/pages/{$page}/unarchive")->assertOk();
        $this->postJson("/lpb/api/editor/pages/{$page}/locales/en/publish")->assertOk();
        $this->getJson('/lpb/api/pages/services?locale=en')->assertOk();

        $this->deleteJson("/lpb/api/editor/pages/{$page}")->assertNoContent();
        $this->getJson('/lpb/api/pages/services?locale=en')->assertNotFound();
        $this->assertNull(app(PageLocaleRepositoryInterface::class)->findBySlug('en', 'services'));
    }

    /**
     * Test a package carries the language versions, renumbers their keys and still imports without them
     */
    public function test_package_round_trip(): void
    {
        $this->localeEditor();
        $page = $this->localePage();
        $this->putJson("/lpb/api/editor/pages/{$page}/locales/en", ['slug' => 'services', 'title' => 'Services', 'missing_policy' => 'block'])->assertCreated();
        $this->translate($page, 'en', $this->english(), 0)->assertOk();
        $this->postJson("/lpb/api/editor/pages/{$page}/publish")->assertOk();
        $this->postJson("/lpb/api/editor/pages/{$page}/locales/en/publish")->assertOk();
        $this->putJson("/lpb/api/editor/pages/{$page}/locales/es", ['slug' => 'servicios'])->assertCreated();

        $path = $this->localePackages[] = sys_get_temp_dir() . '/lpb-locales-' . bin2hex(random_bytes(6));
        $file = Lpb::packages()->export($page, null, $path);
        $reader = new PackageReader($file, PagePackages::maxBytes());
        $this->assertTrue($reader->has(PackageLayout::localeFile('en')));
        $this->assertSame(['en', 'es'], $reader->manifest()['locales']);
        $this->assertSame('pt-BR', $reader->json(PackageLayout::PAGE)['locale']);
        $this->assertNotNull($reader->json(PackageLayout::localeFile('en'))['published']);
        $this->assertNull($reader->json(PackageLayout::localeFile('es'))['published']);

        // Language slugs are taken by the source page until new ones are given
        $this->expectsPackageError(fn () => Lpb::packages()->import($file, new ImportOptions(slug: 'servicos-copia')), "Slug 'services' is already used in 'en'");
        $copy = Lpb::packages()->import($file, new ImportOptions(slug: 'servicos-copia', localeSlugs: ['en' => 'services-copy', 'es' => 'servicios-copia']));
        $copyId = (string) $copy['id'];
        $this->assertSame('pt-BR', $this->getJson("/lpb/api/editor/pages/{$copyId}")->json('locale'));

        $rows = array_column($this->getJson("/lpb/api/editor/pages/{$copyId}/locales")->json('data'), null, 'locale');
        $this->assertSame(['published', 'block', 'Services', false], [$rows['en']['status'], $rows['en']['missing_policy'], $rows['en']['title'], $rows['en']['has_unpublished_changes']]);
        $this->assertSame(['draft', 'servicios-copia'], [$rows['es']['status'], $rows['es']['slug']]);

        $newPromo = $this->getJson("/lpb/api/editor/pages/{$copyId}")->json('tree.blocks.0.widgets.0.id');
        $this->assertNotSame($this->promo, $newPromo);
        $translations = $this->getJson("/lpb/api/editor/pages/{$copyId}/locales/en/translations")->json('translations');
        $this->assertSame('Fast service', $translations["{$newPromo}:/title"]);
        $this->assertSame(['missing' => 0, 'stale' => 0, 'ok' => 7], $this->getJson("/lpb/api/editor/pages/{$copyId}/locales/en/report")->json('summary'));
        $this->assertSame('Fast service', $this->promoOf($this->getJson('/lpb/api/pages/services-copy?locale=en')->assertOk()->json())['title']);

        // A package without locales/ imports as before
        $working = Lpb::packages()->export($page, new ExportOptions(workingOnly: true), $this->localePackages[] = sys_get_temp_dir() . '/lpb-locales-' . bin2hex(random_bytes(6)));
        $this->assertNull((new PackageReader($working, PagePackages::maxBytes()))->json(PackageLayout::localeFile('en'))['published']);
        app(PageRepositoryInterface::class)->delete($page);
        app(PageRepositoryInterface::class)->delete($copyId);
        $plain = $this->postJson('/lpb/api/editor/pages', ['title' => 'Plain', 'slug' => 'plain'])->assertCreated()->json('id');
        $plainFile = Lpb::packages()->export($plain, null, $this->localePackages[] = sys_get_temp_dir() . '/lpb-locales-' . bin2hex(random_bytes(6)));
        $this->assertSame([], (new PackageReader($plainFile, PagePackages::maxBytes()))->names(PackageLayout::LOCALES));
        $this->assertArrayNotHasKey('locales', (new PackageReader($plainFile, PagePackages::maxBytes()))->manifest());
        $imported = Lpb::packages()->import($plainFile, new ImportOptions(slug: 'plain-copy'));
        $this->assertSame([], $this->getJson("/lpb/api/editor/pages/{$imported['id']}/locales")->json('data'));
    }

    /**
     * Test importing a package that puts a language version live needs lpb.publish, even without published.json
     */
    public function test_importing_a_live_language_needs_publish(): void
    {
        $this->localeEditor();
        $page = $this->localePage();
        $this->putJson("/lpb/api/editor/pages/{$page}/locales/en", ['slug' => 'services'])->assertCreated();
        $this->translate($page, 'en', $this->english(), 0)->assertOk();
        $this->postJson("/lpb/api/editor/pages/{$page}/locales/en/publish")->assertOk();
        $path = $this->localePackages[] = sys_get_temp_dir() . '/lpb-locales-' . bin2hex(random_bytes(6));
        $file = Lpb::packages()->export($page, null, $path);

        $this->assertFalse((new PackageReader($file, PagePackages::maxBytes()))->has(PackageLayout::PUBLISHED));
        $this->assertTrue(PagePackages::publishes($file));
        $this->assertFalse(PagePackages::publishes(Lpb::packages()->export($page, new ExportOptions(workingOnly: true), $this->localePackages[] = "{$path}-working")));

        if (class_exists(\ZipArchive::class)) {
            $zip = Lpb::packages()->export($page, null, $this->localePackages[] = "{$path}.zip");
            Gate::define('lpb.publish', fn ($user = null) => false);
            $upload = fn () => new UploadedFile($zip->path, 'page.zip', 'application/zip', null, true);
            $this->post('/lpb/api/editor/pages/import', ['file' => $upload(), 'slug' => 'copia', 'locale_slugs' => ['en' => 'copy']], ['Accept' => 'application/json'])->assertForbidden();
            $this->post('/lpb/api/editor/pages/import', ['file' => $upload(), 'slug' => 'copia', 'locale_slugs' => ['en' => 'copy'], 'draft' => '1'], ['Accept' => 'application/json'])->assertCreated();
        }
    }

    /**
     * Test unpublishing a page takes its language versions offline too
     */
    public function test_unpublish_withdraws_languages(): void
    {
        $this->localeEditor();
        $page = $this->localePage();
        $this->putJson("/lpb/api/editor/pages/{$page}/locales/en", ['slug' => 'services'])->assertCreated();
        $this->postJson("/lpb/api/editor/pages/{$page}/publish")->assertOk();
        $this->postJson("/lpb/api/editor/pages/{$page}/locales/en/publish")->assertOk();
        $this->getJson('/lpb/api/pages/services?locale=en')->assertOk();

        $this->postJson("/lpb/api/editor/pages/{$page}/unpublish")->assertOk();

        $this->getJson('/lpb/api/pages/servicos')->assertNotFound();
        $this->getJson('/lpb/api/pages/services?locale=en')->assertNotFound();
        $this->assertSame('draft', app(PageLocaleRepositoryInterface::class)->findBySlug('en', 'services')['status']);
    }

    /**
     * Test the block policy also refuses stale translations
     */
    public function test_block_policy_refuses_stale_translations(): void
    {
        $this->localeEditor();
        $page = $this->localePage();
        $this->putJson("/lpb/api/editor/pages/{$page}/locales/en", ['slug' => 'services', 'missing_policy' => 'block'])->assertCreated();
        $this->translate($page, 'en', $this->english(), 0)->assertOk();
        $tree = $this->getJson("/lpb/api/editor/pages/{$page}")->json('tree');
        $tree['blocks'][0]['widgets'][0]['config']['title'] = 'Atendimento 24 horas';
        $this->putJson("/lpb/api/editor/pages/{$page}/tree", ['expected_version' => $tree['tree_version'], 'tree' => ['blocks' => $tree['blocks']]])->assertOk();

        $this->assertSame([$this->key('/title')], $this->postJson("/lpb/api/editor/pages/{$page}/locales/en/publish")->assertStatus(409)->json('missing'));
    }

    /**
     * Test deleting a page sends page.deleted for each of its languages
     */
    public function test_delete_webhooks_for_every_language(): void
    {
        $this->localeEditor();
        $page = $this->localePage();
        $this->putJson("/lpb/api/editor/pages/{$page}/locales/en", ['slug' => 'services'])->assertCreated();
        config(['laravel-page-builder.webhooks.endpoints' => ['https://front.example/hook'], 'laravel-page-builder.webhooks.secret' => 'shh']);
        Bus::fake([SendWebhook::class]);

        $this->deleteJson("/lpb/api/editor/pages/{$page}")->assertNoContent();

        $bodies = Bus::dispatched(SendWebhook::class)->map(fn (SendWebhook $job) => json_decode($job->body, true))->all();
        $this->assertSame([['page.deleted', 'default', 'servicos'], ['page.deleted', 'en', 'services']], array_map(fn (array $body) => [$body['event'], $body['locale'], $body['slug']], $bodies));
    }

    /**
     * Test the payload follows the page's language when it changes after a publish
     */
    public function test_payload_follows_the_page_language(): void
    {
        $this->localeEditor();
        $page = $this->localePage();
        $this->postJson("/lpb/api/editor/pages/{$page}/publish")->assertOk();

        $this->patchJson("/lpb/api/editor/pages/{$page}", ['locale' => 'ar'])->assertOk();

        $payload = $this->getJson('/lpb/api/pages/servicos?locale=ar')->assertOk()->json();
        $this->assertSame(['ar', 'rtl'], [$payload['locale'], $payload['dir']]);
    }

    /**
     * Test media translations are still up to date after a package import gives the media new ids
     */
    public function test_imported_media_translations_stay_up_to_date(): void
    {
        Storage::fake('public');
        $this->localeEditor();
        $storage = app(MediaStorage::class);
        [$pt, $en] = [
            $storage->upload(UploadedFile::fake()->createWithContent('pt.png', base64_decode(self::$localePng))),
            $storage->upload(UploadedFile::fake()->createWithContent('en.png', base64_decode(self::$localePng))),
        ];
        $page = $this->localePage(['banner' => ['$media' => $pt['id']]]);
        $this->putJson("/lpb/api/editor/pages/{$page}/locales/en", ['slug' => 'services'])->assertCreated();
        $this->translate($page, 'en', $this->english() + [$this->key('/banner') => $en['id']], 0)->assertOk();
        $this->assertSame(['missing' => 0, 'stale' => 0, 'ok' => 8], $this->getJson("/lpb/api/editor/pages/{$page}/locales/en/report")->json('summary'));

        $file = Lpb::packages()->export($page, null, $this->localePackages[] = sys_get_temp_dir() . '/lpb-locales-' . bin2hex(random_bytes(6)));
        $copy = Lpb::packages()->import($file, new ImportOptions(slug: 'servicos-copia', localeSlugs: ['en' => 'services-copy']));

        $this->assertSame(['missing' => 0, 'stale' => 0, 'ok' => 8], $this->getJson("/lpb/api/editor/pages/{$copy['id']}/locales/en/report")->json('summary'));
    }

    private function expectsPackageError(callable $import, string $message): void
    {
        try {
            $import();
            $this->fail('The import should fail.');
        } catch (PagePackageException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
        }
    }
}
