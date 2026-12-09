<?php
namespace Andmarruda\Lpb\Console;

use Andmarruda\Lpb\Exceptions\InvalidValueException;
use Andmarruda\Lpb\Packages\ImportOptions;
use Andmarruda\Lpb\Packages\PackageFile;
use Andmarruda\Lpb\Packages\PagePackages;
use Illuminate\Console\Command;

/**
 * Imports a page package (ADR 21) as a new page.
 */
class PageImportCommand extends Command
{
    protected $signature = 'lpb:page:import
        {path : Package .zip file or directory}
        {--slug= : Slug of the new page; without it a taken slug fails}
        {--keep-ids : Keep the page, node and revision ids (moving a page)}
        {--draft : Import unpublished}
        {--reuse-media : Reuse media with the same file on the target disk}';

    protected $description = 'Import a page package as a new page';

    public function handle(PagePackages $packages): int
    {
        try {
            $page = $packages->import(PackageFile::at((string) $this->argument('path')), new ImportOptions(
                slug: $this->option('slug') ?: null,
                keepIds: (bool) $this->option('keep-ids'),
                draft: (bool) $this->option('draft'),
                reuseMedia: (bool) $this->option('reuse-media'),
            ));
        } catch (InvalidValueException $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }

        $this->info("Imported '{$page['slug']}' ({$page['id']}, {$page['status']}).");
        return self::SUCCESS;
    }
}
