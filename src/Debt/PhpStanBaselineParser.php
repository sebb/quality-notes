<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Debt;

use Closure;
use InvalidArgumentException;
use Nette\Neon\Exception as NeonException;
use Nette\Neon\Neon;
use Sebb\QualityNotes\Support\PathHelper;
use Sebb\QualityNotes\Support\TextHelper;

final readonly class PhpStanBaselineParser extends AbstractBaselineParser
{
    public const string TOOL_SLUG = 'phpstan';

    public function toolSlug(): string
    {
        return self::TOOL_SLUG;
    }

    public function parseFile(string $filePath, ?string $workspaceRoot = null): ToolDebtSummary
    {
        $activeStack = [];
        $loaded = [];
        $workspaceRoots = PathHelper::resolveWorkspaceRoots($workspaceRoot);

        return $this->parseFileRecursive($filePath, $workspaceRoots, $activeStack, $loaded);
    }

    /**
     * @param ?Closure(string): ?string $includeLoader
     */
    public function parseContent(
        string $content,
        string $baselineRelativePath,
        ?Closure $includeLoader = null,
    ): ToolDebtSummary {
        $activeStack = [];
        $loaded = [];
        $normalizedBaselinePath = $this->normalizeRelativePath(str_replace('\\', '/', $baselineRelativePath));

        return $this->parseContentRecursive($content, $normalizedBaselinePath, $includeLoader, $activeStack, $loaded);
    }

    /**
     * @param list<string>        $workspaceRoots
     * @param array<string, true> $activeStack
     * @param array<string, true> $loaded
     */
    private function parseFileRecursive(
        string $filePath,
        array $workspaceRoots,
        array &$activeStack,
        array &$loaded,
    ): ToolDebtSummary {
        $canonicalPath = realpath($filePath) ?: $filePath;
        if (isset($activeStack[$canonicalPath])) {
            throw new InvalidArgumentException(sprintf('Circular include detected in PHPStan baseline "%s".', $filePath));
        }

        if (isset($loaded[$canonicalPath])) {
            return new ToolDebtSummary(total: 0, items: []);
        }

        $content = $this->readBaselineFile($filePath, 'PHPStan', $this->maxFileBytes);

        $activeStack[$canonicalPath] = true;

        try {
            $decoded = $this->decodeNeon($content, $filePath);
            $loaded[$canonicalPath] = true;
            if ($decoded === null) {
                return new ToolDebtSummary(total: 0, items: []);
            }

            $basePath = $workspaceRoots !== [] ? $canonicalPath : $filePath;
            $baseDir = $this->resolveDirectory($basePath);
            $summary = $this->extractSummaryFromDecoded($decoded, $baseDir, $workspaceRoots, $filePath);

            return $this->mergeFileIncludes($decoded, $baseDir, $workspaceRoots, $activeStack, $loaded, $summary, $filePath);
        } finally {
            unset($activeStack[$canonicalPath]);
        }
    }

    /**
     * @param ?Closure(string): ?string $includeLoader
     * @param array<string, true>       $activeStack
     * @param array<string, true>       $loaded
     */
    private function parseContentRecursive(
        string $content,
        string $baselineRelativePath,
        ?Closure $includeLoader,
        array &$activeStack,
        array &$loaded,
    ): ToolDebtSummary {
        $this->assertContentWithinLimit($content, $baselineRelativePath, 'PHPStan', $this->maxFileBytes);

        $activeStack[$baselineRelativePath] = true;

        try {
            $decoded = $this->decodeNeon($content, $baselineRelativePath);
            $loaded[$baselineRelativePath] = true;
            if ($decoded === null) {
                return new ToolDebtSummary(total: 0, items: []);
            }

            $baseDir = $this->resolveDirectory($baselineRelativePath);
            $summary = $this->extractSummaryFromDecoded($decoded, $baseDir, [], $baselineRelativePath);

            return $this->mergeContentIncludes($decoded, $baseDir, $includeLoader, $activeStack, $loaded, $summary, $baselineRelativePath);
        } finally {
            unset($activeStack[$baselineRelativePath]);
        }
    }

    /**
     * @return ?array<array-key, mixed>
     */
    private function decodeNeon(string $content, string $sourceLabel): ?array
    {
        $content = TextHelper::stripUtf8Bom($content);

        try {
            $decoded = Neon::decode($content);
        } catch (NeonException $e) {
            throw new InvalidArgumentException(sprintf('Invalid NEON in PHPStan baseline "%s": %s', $sourceLabel, $e->getMessage()), 0, $e);
        }

        if ($decoded === null) {
            return null;
        }

        if (!is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
            throw new InvalidArgumentException(sprintf('PHPStan baseline "%s" must decode to a NEON map.', $sourceLabel));
        }

        return $decoded;
    }

    /**
     * @param array<array-key, mixed> $decoded
     * @param list<string>            $workspaceRoots
     */
    private function extractSummaryFromDecoded(
        array $decoded,
        string $baseDir,
        array $workspaceRoots,
        string $sourceLabel,
    ): ToolDebtSummary {
        $parameters = $decoded['parameters'] ?? null;
        if ($parameters === null) {
            return new ToolDebtSummary(total: 0, items: []);
        }

        if (!is_array($parameters) || ($parameters !== [] && array_is_list($parameters))) {
            throw new InvalidArgumentException(sprintf('PHPStan baseline "%s" must have a "parameters" map.', $sourceLabel));
        }

        $ignoreErrors = $parameters['ignoreErrors'] ?? null;
        if ($ignoreErrors === null) {
            return new ToolDebtSummary(total: 0, items: []);
        }

        if (!is_array($ignoreErrors)) {
            throw new InvalidArgumentException(sprintf('PHPStan baseline "%s" must have an "ignoreErrors" list.', $sourceLabel));
        }

        $total = 0;
        $items = [];

        foreach ($ignoreErrors as $entry) {
            if (is_string($entry)) {
                $this->recordItemCount($total, $items, null, 1);
                continue;
            }

            if (!is_array($entry)) {
                throw new InvalidArgumentException(sprintf('Invalid ignoreErrors entry in PHPStan baseline "%s".', $sourceLabel));
            }

            $this->accumulateIgnoreEntry($entry, $baseDir, $workspaceRoots, $sourceLabel, $total, $items);
        }

        return $this->buildToolSummary($total, $items);
    }

    /**
     * @param array<array-key, mixed> $entry
     * @param list<string>            $workspaceRoots
     * @param array<string, int>      $items
     */
    private function accumulateIgnoreEntry(
        array $entry,
        string $baseDir,
        array $workspaceRoots,
        string $sourceLabel,
        int &$total,
        array &$items,
    ): void {
        $this->assertValidEntryCombinations($entry, $sourceLabel);

        $count = $this->parseEntryCount($entry, $sourceLabel);
        $paths = $this->parseEntryPaths($entry, $sourceLabel);

        if ($paths === []) {
            $this->recordItemCount($total, $items, null, $count);

            return;
        }

        foreach ($paths as $rawPath) {
            $normalized = $this->resolveItemPath($rawPath, $baseDir, $workspaceRoots);
            $this->recordItemCount($total, $items, $normalized, $count);
        }
    }

    /**
     * @param array<array-key, mixed> $entry
     */
    private function assertValidEntryCombinations(array $entry, string $sourceLabel): void
    {
        if (
            array_key_exists('paths', $entry)
            && $entry['paths'] !== null
            && array_key_exists('count', $entry)
            && $entry['count'] !== null
        ) {
            throw new InvalidArgumentException(sprintf('PHPStan baseline "%s" cannot combine "paths" with "count" in an ignoreErrors entry.', $sourceLabel));
        }

        if (
            array_key_exists('path', $entry)
            && $entry['path'] !== null
            && array_key_exists('paths', $entry)
            && $entry['paths'] !== null
        ) {
            throw new InvalidArgumentException(sprintf('PHPStan baseline "%s" cannot combine "path" with "paths" in an ignoreErrors entry.', $sourceLabel));
        }
    }

    /**
     * @param array<array-key, mixed> $entry
     */
    private function parseEntryCount(array $entry, string $sourceLabel): int
    {
        if (!array_key_exists('count', $entry) || $entry['count'] === null) {
            return 1;
        }

        $count = $entry['count'];
        if (!is_int($count) || $count < 0) {
            throw new InvalidArgumentException(sprintf('Invalid ignoreErrors count in PHPStan baseline "%s": expected a non-negative integer.', $sourceLabel));
        }

        return $count;
    }

    /**
     * @param array<array-key, mixed> $entry
     *
     * @return list<string>
     */
    private function parseEntryPaths(array $entry, string $sourceLabel): array
    {
        $paths = [];
        $singlePath = $this->parseSinglePath($entry, $sourceLabel);
        if ($singlePath !== null) {
            $paths[] = $singlePath;
        }

        return [...$paths, ...$this->parsePathsList($entry, $sourceLabel)];
    }

    /**
     * @param array<array-key, mixed> $entry
     */
    private function parseSinglePath(array $entry, string $sourceLabel): ?string
    {
        if (!array_key_exists('path', $entry) || $entry['path'] === null) {
            return null;
        }

        if (!is_string($entry['path']) || trim($entry['path']) === '') {
            throw new InvalidArgumentException(sprintf('Invalid ignoreErrors path in PHPStan baseline "%s".', $sourceLabel));
        }

        return $entry['path'];
    }

    /**
     * @param array<array-key, mixed> $entry
     *
     * @return list<string>
     */
    private function parsePathsList(array $entry, string $sourceLabel): array
    {
        if (!array_key_exists('paths', $entry) || $entry['paths'] === null) {
            return [];
        }

        if (!is_array($entry['paths'])) {
            throw new InvalidArgumentException(sprintf('Invalid ignoreErrors paths list in PHPStan baseline "%s".', $sourceLabel));
        }

        $paths = [];
        foreach ($entry['paths'] as $path) {
            if (!is_string($path) || trim($path) === '') {
                throw new InvalidArgumentException(sprintf('Invalid ignoreErrors paths entry in PHPStan baseline "%s".', $sourceLabel));
            }
            $paths[] = $path;
        }

        return $paths;
    }

    /**
     * @param array<array-key, mixed> $decoded
     * @param list<string>            $workspaceRoots
     * @param array<string, true>     $activeStack
     * @param array<string, true>     $loaded
     */
    private function mergeFileIncludes(
        array $decoded,
        string $baseDir,
        array $workspaceRoots,
        array &$activeStack,
        array &$loaded,
        ToolDebtSummary $summary,
        string $sourceLabel,
    ): ToolDebtSummary {
        foreach ($this->extractIncludes($decoded, $sourceLabel) as $include) {
            $includePath = $this->joinPath($baseDir, $include);
            if ($workspaceRoots !== []) {
                $this->assertFileIncludeWithinWorkspace($includePath, $workspaceRoots, $include);
            }
            $summary = $summary->add($this->parseFileRecursive($includePath, $workspaceRoots, $activeStack, $loaded));
        }

        return $summary;
    }

    /**
     * @param array<array-key, mixed>   $decoded
     * @param ?Closure(string): ?string $includeLoader
     * @param array<string, true>       $activeStack
     * @param array<string, true>       $loaded
     */
    private function mergeContentIncludes(
        array $decoded,
        string $baseDir,
        ?Closure $includeLoader,
        array &$activeStack,
        array &$loaded,
        ToolDebtSummary $summary,
        string $sourceLabel,
    ): ToolDebtSummary {
        $includes = $this->extractIncludes($decoded, $sourceLabel);
        if ($includes === []) {
            return $summary;
        }

        if ($includeLoader === null) {
            throw new InvalidArgumentException(sprintf('PHPStan baseline "%s" contains "includes", but no include loader was provided.', $sourceLabel));
        }

        foreach ($includes as $include) {
            $includeRelPath = $this->normalizeRelativePath($this->joinPath($baseDir, $include));
            if (
                PathHelper::isAbsolute($includeRelPath)
                || $includeRelPath === '..'
                || str_starts_with($includeRelPath, '../')
            ) {
                throw new InvalidArgumentException(sprintf('Included PHPStan baseline "%s" resolves outside the workspace root.', $include));
            }
            if (isset($activeStack[$includeRelPath])) {
                throw new InvalidArgumentException(sprintf('Circular include detected in PHPStan baseline "%s".', $includeRelPath));
            }
            if (isset($loaded[$includeRelPath])) {
                continue;
            }

            $includeContent = $includeLoader($includeRelPath);
            if ($includeContent === null) {
                throw new InvalidArgumentException(sprintf('Included PHPStan baseline file "%s" does not exist.', $includeRelPath));
            }

            $summary = $summary->add($this->parseContentRecursive($includeContent, $includeRelPath, $includeLoader, $activeStack, $loaded));
        }

        return $summary;
    }

    /**
     * @param array<array-key, mixed> $decoded
     *
     * @return list<string>
     */
    private function extractIncludes(array $decoded, string $sourceLabel): array
    {
        if (!array_key_exists('includes', $decoded) || $decoded['includes'] === null) {
            return [];
        }

        if (!is_array($decoded['includes'])) {
            throw new InvalidArgumentException(sprintf('PHPStan baseline "%s" must have an "includes" list.', $sourceLabel));
        }

        $includes = [];
        foreach ($decoded['includes'] as $include) {
            if (!is_string($include) || trim($include) === '') {
                throw new InvalidArgumentException(sprintf('Invalid "includes" entry in PHPStan baseline "%s".', $sourceLabel));
            }
            $includes[] = $include;
        }

        return $includes;
    }

    /**
     * @param list<string> $workspaceRoots
     */
    private function assertFileIncludeWithinWorkspace(string $includePath, array $workspaceRoots, string $rawInclude): void
    {
        if (!$this->isPathWithinWorkspaceRoots($includePath, $workspaceRoots)) {
            throw new InvalidArgumentException(sprintf('Included PHPStan baseline "%s" resolves outside the workspace root.', $rawInclude));
        }

        $realPath = realpath($includePath);
        if ($realPath !== false && !$this->isPathWithinWorkspaceRoots($realPath, $workspaceRoots)) {
            throw new InvalidArgumentException(sprintf('Included PHPStan baseline "%s" resolves outside the workspace root.', $rawInclude));
        }
    }

    /**
     * @param list<string> $workspaceRoots
     */
    private function isPathWithinWorkspaceRoots(string $path, array $workspaceRoots): bool
    {
        $normalized = PathHelper::normalizePath($path);

        foreach ($workspaceRoots as $root) {
            if ($normalized === $root || str_starts_with($normalized, $root . '/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $workspaceRoots
     */
    private function resolveItemPath(string $rawPath, string $baseDir, array $workspaceRoots): string
    {
        $joined = PathHelper::isAbsolute($rawPath)
            ? $rawPath
            : $this->joinPath($baseDir, $rawPath);

        return PathHelper::stripWorkspaceRoot($joined, $workspaceRoots);
    }

    private function resolveDirectory(string $filePath): string
    {
        return dirname(str_replace('\\', '/', $filePath));
    }

    private function joinPath(string $baseDir, string $relativeOrAbsolute): string
    {
        if (PathHelper::isAbsolute($relativeOrAbsolute) || $baseDir === '.' || $baseDir === '') {
            return $relativeOrAbsolute;
        }

        return rtrim($baseDir, '/\\') . '/' . $relativeOrAbsolute;
    }

    private function normalizeRelativePath(string $path): string
    {
        return PathHelper::normalizePath($path);
    }
}
