<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Analysis;

use InvalidArgumentException;
use Sebb\QualityNotes\Support\PathHelper;
use Symfony\Component\Finder\Finder;

final readonly class PhpFileCollector
{
    /**
     * @param list<string> $paths
     *
     * @return list<string>
     */
    public function collect(array $paths, ?string $workspaceRoot = null): array
    {
        $collected = [];
        $baseDir = $workspaceRoot !== null && $workspaceRoot !== ''
            ? rtrim(str_replace('\\', '/', $workspaceRoot), '/')
            : null;

        foreach ($paths as $rawPath) {
            foreach ($this->collectFromPath($rawPath, $baseDir) as $filePath) {
                $collected[$filePath] = true;
            }
        }

        $files = array_keys($collected);
        sort($files);

        return $files;
    }

    /**
     * @return list<string>
     */
    private function collectFromPath(string $rawPath, ?string $baseDir): array
    {
        $candidate = str_replace('\\', '/', $rawPath);
        $resolved = ($baseDir !== null && !PathHelper::isAbsolute($candidate))
            ? $baseDir . '/' . ltrim($candidate, '/')
            : $candidate;

        if (is_file($resolved)) {
            $real = realpath($resolved) ?: $resolved;

            return [str_replace('\\', '/', $real)];
        }

        if (!is_dir($resolved)) {
            throw new InvalidArgumentException(sprintf('Source path "%s" does not exist.', $rawPath));
        }

        $finder = (new Finder())
            ->files()
            ->in($resolved)
            ->name('*.php');

        if (!str_contains('/' . trim($candidate, '/') . '/', '/vendor/')) {
            $finder->exclude('vendor');
        }

        $files = [];
        foreach ($finder as $file) {
            $real = $file->getRealPath() ?: $file->getPathname();
            $files[] = str_replace('\\', '/', $real);
        }

        return $files;
    }
}
