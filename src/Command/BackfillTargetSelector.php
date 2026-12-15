<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Command;

use InvalidArgumentException;
use Sebb\QualityNotes\Git\HistoryEntry;
use Sebb\QualityNotes\Snapshot\MetricSection;
use Sebb\QualityNotes\Support\PathHelper;

final readonly class BackfillTargetSelector
{
    /**
     * @param list<HistoryEntry> $entries
     * @param list<string>       $requestedDebtTools
     *
     * @return list<HistoryEntry>
     */
    public function selectTargets(
        array $entries,
        bool $force,
        bool $runCoverage,
        bool $runAst,
        array $requestedDebtTools,
    ): array {
        return array_reverse(array_values(array_filter(
            $entries,
            fn (HistoryEntry $entry): bool => $this->needsBackfill($entry, $force, $runCoverage, $runAst, $requestedDebtTools),
        )));
    }

    /**
     * @param list<string> $source
     *
     * @return list<string>
     */
    public function normalizeSourcePaths(array $source, string $repositoryRoot): array
    {
        $roots = PathHelper::resolveWorkspaceRoots($repositoryRoot);

        return array_map(
            fn (string $rawPath): string => $this->normalizeSinglePath($rawPath, $roots),
            $source,
        );
    }

    /**
     * @param array<string, list<string>> $baselinesByTool
     *
     * @return array<string, list<string>>
     */
    public function normalizeBaselinesByTool(array $baselinesByTool, string $repositoryRoot): array
    {
        return array_map(
            fn (array $paths): array => $this->normalizeSourcePaths($paths, $repositoryRoot),
            $baselinesByTool,
        );
    }

    /**
     * @param list<string> $requestedDebtTools
     */
    private function needsBackfill(
        HistoryEntry $entry,
        bool $force,
        bool $runCoverage,
        bool $runAst,
        array $requestedDebtTools,
    ): bool {
        if ($force || $entry->snapshot === null) {
            return true;
        }

        if ($runCoverage && !$entry->snapshot->hasSection(MetricSection::Coverage)) {
            return true;
        }

        if ($runAst && (!$entry->snapshot->hasSection(MetricSection::Complexity) || !$entry->snapshot->hasSection(MetricSection::Types))) {
            return true;
        }

        return array_any(
            $requestedDebtTools,
            static fn (string $toolSlug): bool => !isset($entry->snapshot->debt?->tools[$toolSlug]),
        );
    }

    /**
     * @param list<string> $roots
     */
    private function normalizeSinglePath(string $rawPath, array $roots): string
    {
        if (PathHelper::isAbsolute($rawPath)) {
            $real = realpath($rawPath);
            $checkPath = $real !== false
                ? rtrim(PathHelper::normalizePath($real), '/')
                : rtrim(PathHelper::normalizePath($rawPath), '/');

            foreach ($roots as $root) {
                if ($checkPath === $root) {
                    return '.';
                }

                if (str_starts_with($checkPath, $root . '/')) {
                    return substr($checkPath, strlen($root) + 1);
                }
            }

            throw new InvalidArgumentException(sprintf('Source path "%s" must be inside the repository root.', $rawPath));
        }

        $normalized = PathHelper::normalizePath($rawPath);
        if ($normalized === '..' || str_starts_with($normalized, '../')) {
            throw new InvalidArgumentException(sprintf('Source path "%s" cannot traverse outside the repository root.', $rawPath));
        }

        return $normalized === '' ? '.' : $normalized;
    }
}
