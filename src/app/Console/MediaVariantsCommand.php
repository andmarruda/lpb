<?php
namespace Andmarruda\Lpb\Console;

use Andmarruda\Lpb\Contracts\MediaRepositoryInterface;
use Andmarruda\Lpb\Discovery\ShareImages;
use Andmarruda\Lpb\Media\MediaStorage;
use Illuminate\Console\Command;
use Throwable;

/**
 * Make the variants of existing images (ADR 27), and fill in the width and
 * height of images stored before sizes were recorded. Images that already
 * have variants are skipped unless --force.
 */
class MediaVariantsCommand extends Command
{
    protected $signature = 'lpb:media:variants
        {--id=* : Only these media ids}
        {--force : Make them again for images that have them}';

    protected $description = 'Make the responsive variants of existing images';

    public function handle(MediaRepositoryInterface $media, MediaStorage $storage): int
    {
        $ids = array_map('strval', (array) $this->option('id'));
        $made = 0;
        $skipped = 0;
        $failed = 0;

        foreach (MediaStorage::VARIANT_TYPES as $type) {
            foreach ($media->getByMimeType($type) as $record) {
                // Share images are never shown in a page
                if (($ids !== [] && !in_array((string) $record['id'], $ids, true)) || ($record['collection'] ?? null) === ShareImages::COLLECTION) {
                    continue;
                }
                $meta = (array) ($record['meta'] ?? []);
                $sized = isset($meta['width'], $meta['height']);
                if ($sized && !$this->option('force') && (!empty($meta['variants']) || !$storage->wantsVariants($record))) {
                    $skipped++;
                    continue;
                }
                try {
                    $updated = $storage->makeVariants($record['id']);
                } catch (Throwable $e) {
                    $failed++;
                    $this->warn("Media {$record['id']}: {$e->getMessage()}");
                    continue;
                }
                if ($updated === null) {
                    $failed++;
                    $this->warn("Media {$record['id']}: its file is missing.");
                    continue;
                }
                $made++;
                $count = count((array) ($updated['meta']['variants'] ?? []));
                $this->line("Media {$record['id']} ({$record['filename']}): {$count} variant(s).");
            }
        }

        $this->info("Updated {$made} image(s), skipped {$skipped}, failed {$failed}.");
        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
