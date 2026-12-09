<?php
namespace Andmarruda\Lpb\Packages;

use Andmarruda\Lpb\Exceptions\PagePackageException;

/**
 * Names inside a page package (ADR 21):
 *
 *     manifest.json
 *     page.json, tree.json, published.json
 *     revisions/0001.json, ...
 *     media/<key>/file
 *     media/<key>/parts/<name>.<ext>
 *     locales/<locale>.json (ADR 22)
 *
 * Later additions add names here; every file except the manifest is
 * listed in its checksums.
 */
final class PackageLayout
{
    /** Version of the package layout; changes only when the layout changes */
    public const FORMAT = 1;

    public const MANIFEST = 'manifest.json';
    public const PAGE = 'page.json';
    public const TREE = 'tree.json';
    public const PUBLISHED = 'published.json';
    public const REVISIONS = 'revisions/';
    public const LOCALES = 'locales/';

    public const MEDIA_KEY_PATTERN = '/^m[1-9][0-9]*$/';

    private const NAME_PATTERN = '#^[A-Za-z0-9_-][A-Za-z0-9._-]*(/[A-Za-z0-9_-][A-Za-z0-9._-]*)*$#';

    public static function mediaFile(string $key): string
    {
        return "media/{$key}/file";
    }

    public static function partFile(string $key, string $name, string $extension): string
    {
        return "media/{$key}/parts/{$name}.{$extension}";
    }

    /**
     * A language version: its row, translations and published revision (ADR 22).
     */
    public static function localeFile(string $locale): string
    {
        return self::LOCALES . $locale . '.json';
    }

    public static function revisionFile(int $index): string
    {
        return self::REVISIONS . sprintf('%04d', $index) . '.json';
    }

    /**
     * A relative name without traversal, absolute paths or odd characters.
     *
     * @throws PagePackageException
     */
    public static function assertName(string $name): string
    {
        if (!preg_match(self::NAME_PATTERN, $name) || str_contains($name, '..')) {
            throw new PagePackageException("Invalid file name '{$name}' in the package.");
        }
        return $name;
    }
}
