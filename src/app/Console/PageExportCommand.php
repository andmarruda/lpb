<?php
namespace Andmarruda\Lpb\Console;

use Andmarruda\Lpb\Contracts\PageRepositoryInterface;
use Andmarruda\Lpb\Exceptions\InvalidValueException;
use Andmarruda\Lpb\Packages\ExportOptions;
use Andmarruda\Lpb\Packages\PagePackages;
use Illuminate\Console\Command;

/**
 * Exports a page as a package (ADR 21): a .zip path writes a zip file, any
 * other path a directory.
 */
class PageExportCommand extends Command
{
    protected $signature = 'lpb:page:export
        {page : Page id or slug}
        {path : Target .zip file or directory}
        {--with-revisions : Add the revision history}
        {--working-only : Leave the published revision out}';

    protected $description = 'Export a page and its media as a page package';

    public function handle(PageRepositoryInterface $pages, PagePackages $packages): int
    {
        $key = (string) $this->argument('page');
        $page = $pages->findBySlug($key) ?? rescue(fn () => $pages->find($key), null, false);
        if (!$page) {
            $this->error("Page '{$key}' not found.");
            return self::FAILURE;
        }

        try {
            $file = $packages->export($page, new ExportOptions(
                withRevisions: (bool) $this->option('with-revisions'),
                workingOnly: (bool) $this->option('working-only'),
            ), (string) $this->argument('path'));
        } catch (InvalidValueException $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }

        $this->info("Exported '{$page['slug']}' to {$file->path}.");
        return self::SUCCESS;
    }
}
