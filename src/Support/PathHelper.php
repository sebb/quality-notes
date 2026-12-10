<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Support;

final readonly class PathHelper
{
    public static function isAbsolute(string $path): bool
    {
        return str_starts_with($path, '/') || preg_match('/^[a-zA-Z]:[\/\\\\]/', $path) === 1;
    }

    /**
     * Lexically normalize slashes, "." and ".." segments without requiring the path to exist on disk.
     */
    public static function normalizePath(string $path): string
    {
        $posix = str_replace('\\', '/', $path);
        $prefix = '';

        if (preg_match('/^([a-zA-Z]:)\/(.*)$/', $posix, $matches) === 1) {
            $prefix = $matches[1] . '/';
            $posix = $matches[2];
        } elseif (str_starts_with($posix, '/')) {
            $prefix = '/';
            $posix = ltrim($posix, '/');
        }

        $segments = [];
        foreach (explode('/', $posix) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }

            if ($segment === '..') {
                if ($segments !== [] && end($segments) !== '..') {
                    array_pop($segments);
                } elseif ($prefix === '') {
                    $segments[] = '..';
                }

                continue;
            }

            $segments[] = $segment;
        }

        $joined = implode('/', $segments);
        if ($prefix !== '') {
            return $prefix . $joined;
        }

        return $joined !== '' ? $joined : '.';
    }
}
