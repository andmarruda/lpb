<?php
namespace Andmarruda\Lpb\Media;

use finfo;

/**
 * Detects a file's MIME type from its contents, never from its name or the
 * type the client sent.
 *
 * On top of libmagic, recognises the animation formats of the scene widget
 * (ADR 15), which libmagic reports inconsistently across versions:
 *
 * - glTF binary (.glb) by its "glTF" magic header: model/gltf-binary;
 * - Lottie JSON: application/json, and only when the JSON is a Lottie
 *   animation (top-level v, fr, ip, op and layers). Other JSON files are
 *   reported as text/plain, so allowing application/json in media.mimes
 *   allows Lottie and nothing else.
 */
final class MediaType
{
    public const LOTTIE = 'application/json';

    public const GLB = 'model/gltf-binary';

    /** Lottie files with embedded images can be large; JSON above this is not parsed */
    private const MAX_JSON_BYTES = 64 * 1024 * 1024;

    public static function detect(string $path): string
    {
        $mime = strtolower((string) (new finfo(FILEINFO_MIME_TYPE))->file($path));

        if (in_array($mime, ['application/octet-stream', self::GLB], true)) {
            return self::header($path) === 'glTF' ? self::GLB : 'application/octet-stream';
        }
        if (in_array($mime, ['application/json', 'text/plain'], true)) {
            return self::isLottie($path) ? self::LOTTIE : 'text/plain';
        }
        return $mime;
    }

    /**
     * The file extension for a detected type, when the default mapping has none or a wrong one.
     */
    public static function extension(string $mime): ?string
    {
        return match ($mime) {
            self::GLB => 'glb',
            self::LOTTIE => 'json',
            default => null,
        };
    }

    private static function header(string $path): string
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return '';
        }
        try {
            return (string) fread($handle, 4);
        } finally {
            fclose($handle);
        }
    }

    private static function isLottie(string $path): bool
    {
        $size = @filesize($path);
        if ($size === false || $size === 0 || $size > self::MAX_JSON_BYTES) {
            return false;
        }
        $data = json_decode((string) file_get_contents($path), true, 512);
        if (!is_array($data) || array_is_list($data)) {
            return false;
        }
        foreach (['v', 'fr', 'ip', 'op', 'layers'] as $key) {
            if (!array_key_exists($key, $data)) {
                return false;
            }
        }
        return is_string($data['v']) && is_numeric($data['fr']) && is_numeric($data['ip']) && is_numeric($data['op']) && is_array($data['layers']);
    }
}
