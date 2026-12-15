<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Support;

final readonly class PathHelper
{
    public static function isAbsolute(string $path): bool
    {
        return str_starts_with($path, '/')
            || str_starts_with($path, '\\\\')
            || preg_match('/^[a-zA-Z]:[\/\\\\]/', $path) === 1;
    }

    /**
     * Lexically normalize slashes, "." and ".." segments without requiring the path to exist on disk.
     */
    public static function normalizePath(string $path): string
    {
        [$prefix, $relative] = self::extractRootPrefix(str_replace('\\', '/', $path));

        $segments = [];
        foreach (explode('/', $relative) as $segment) {
            self::applySegment($segments, $segment, $prefix !== '');
        }

        $joined = implode('/', $segments);
        if ($prefix !== '') {
            return $prefix . $joined;
        }

        return $joined !== '' ? $joined : '.';
    }

    /**
     * @return list<string>
     */
    public static function resolveWorkspaceRoots(?string $workspaceRoot): array
    {
        if ($workspaceRoot === null || trim($workspaceRoot) === '') {
            return [];
        }

        $normalized = self::trimTrailingSlashes(self::normalizePath($workspaceRoot));
        $real = realpath($workspaceRoot);
        $normalizedReal = $real !== false ? self::trimTrailingSlashes(self::normalizePath($real)) : null;

        return array_values(array_unique(array_filter(
            [$normalized, $normalizedReal],
            static fn (?string $root): bool => $root !== null && $root !== '',
        )));
    }

    /**
     * Return workspace roots with exactly one trailing slash, preserving the filesystem root as "/".
     *
     * @return list<string>
     */
    public static function resolveWorkspaceRootPrefixes(?string $workspaceRoot): array
    {
        $prefixes = array_map(
            static fn (string $root): string => str_ends_with($root, '/') ? $root : $root . '/',
            self::resolveWorkspaceRoots($workspaceRoot),
        );

        return array_values(array_unique($prefixes));
    }

    /**
     * @param list<string> $workspaceRoots
     */
    public static function stripWorkspaceRoot(string $path, array $workspaceRoots): string
    {
        $normalized = self::normalizePath($path);

        foreach ($workspaceRoots as $root) {
            $stripped = self::stripMatchingRoot($normalized, $root);
            if ($stripped !== null) {
                return $stripped;
            }
        }

        return $normalized;
    }

    private static function stripMatchingRoot(string $normalizedPath, string $root): ?string
    {
        $normalizedRoot = rtrim(self::normalizePath($root), '/');

        if ($normalizedRoot === '') {
            return str_starts_with($normalizedPath, '/')
                ? self::relativeOrDot(ltrim($normalizedPath, '/'))
                : null;
        }

        if ($normalizedPath === $normalizedRoot) {
            return '.';
        }

        $prefix = $normalizedRoot . '/';
        if (!str_starts_with($normalizedPath, $prefix)) {
            return null;
        }

        return self::relativeOrDot(substr($normalizedPath, strlen($prefix)));
    }

    private static function relativeOrDot(string $path): string
    {
        return $path !== '' ? $path : '.';
    }

    private static function trimTrailingSlashes(string $path): string
    {
        $trimmed = rtrim($path, '/');

        if ($trimmed === '' && str_starts_with($path, '/')) {
            return '/';
        }

        return $trimmed;
    }

    /**
     * @return array{string, string}
     */
    private static function extractRootPrefix(string $posix): array
    {
        if (preg_match('/^([a-zA-Z]:)\/(.*)$/', $posix, $matches) === 1) {
            return [$matches[1] . '/', $matches[2]];
        }

        if (str_starts_with($posix, '/')) {
            return ['/', ltrim($posix, '/')];
        }

        return ['', $posix];
    }

    /**
     * @param list<string> $segments
     */
    private static function applySegment(array &$segments, string $segment, bool $isAbsolute): void
    {
        if ($segment === '' || $segment === '.') {
            return;
        }

        if ($segment !== '..') {
            $segments[] = $segment;

            return;
        }

        if ($segments !== [] && end($segments) !== '..') {
            array_pop($segments);

            return;
        }

        if (!$isAbsolute) {
            $segments[] = '..';
        }
    }
}
