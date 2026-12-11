<?php

namespace Bit16\EasyMultitenancy\Support;

/**
 * Paths compared with the folders of the app (base_path(), storage_path()).
 * On Windows a path may mix "\" and "/" (storage_path('app/images') gives
 * C:\app\storage\app/images), the case of its letters does not matter, and
 * the same folder may be written in two ways (the short name RUNNER~1 of
 * runneradmin): the real paths are compared when the paths as written differ.
 *
 * @internal
 */
final class FilePath
{
    /**
     * The path relative to the folder, with "/" on every system
     * ("tests/Feature/OrdersTest.php"), or the path as it is when outside.
     */
    public static function relativeTo(string $path, string $folder, ?bool $windows = null): string
    {
        return self::compare($path, $folder, $windows ?? DIRECTORY_SEPARATOR === '\\') ?? $path;
    }

    /**
     * Whether the path is the folder or is in it.
     */
    public static function isWithin(string $path, string $folder, ?bool $windows = null): bool
    {
        return self::compare($path, $folder, $windows ?? DIRECTORY_SEPARATOR === '\\') !== null;
    }

    private static function compare(string $path, string $folder, bool $windows): ?string
    {
        $relative = self::below($path, $folder, $windows);

        if ($relative === null && ($realPath = realpath($path)) !== false && ($realFolder = realpath($folder)) !== false) {
            $relative = self::below($realPath, $realFolder, $windows);
        }

        return $relative;
    }

    /**
     * What follows the folder in the path ("" for the folder itself), or null
     * when the path is not in the folder.
     */
    private static function below(string $path, string $folder, bool $windows): ?string
    {
        if ($windows) {
            $path = str_replace('\\', '/', $path);
            $folder = str_replace('\\', '/', $folder);
        }

        $folder = rtrim($folder, '/').'/';
        $prefix = substr(rtrim($path, '/').'/', 0, strlen($folder));

        if ($windows ? strcasecmp($prefix, $folder) !== 0 : $prefix !== $folder) {
            return null;
        }

        return rtrim((string) substr($path, strlen($folder)), '/');
    }
}
