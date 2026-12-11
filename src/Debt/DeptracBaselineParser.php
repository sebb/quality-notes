<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Debt;

use Closure;
use InvalidArgumentException;
use Sebb\QualityNotes\Support\PathHelper;
use Sebb\QualityNotes\Support\TextHelper;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

final readonly class DeptracBaselineParser implements BaselineParserInterface
{
    public const string TOOL_SLUG = 'deptrac';

    /** @var list<string> */
    private const array SECTION_KEYS = ['deptrac', 'parameters'];

    public function toolSlug(): string
    {
        return self::TOOL_SLUG;
    }

    public function parseFile(string $filePath, ?string $workspaceRoot = null): ToolDebtSummary
    {
        $content = is_file($filePath) ? @file_get_contents($filePath) : false;
        if ($content === false) {
            throw new InvalidArgumentException(sprintf('Deptrac baseline file "%s" does not exist or is not readable.', $filePath));
        }

        return $this->parseYamlContent($content, PathHelper::resolveWorkspaceRoots($workspaceRoot), $filePath);
    }

    /**
     * @param ?Closure(string): ?string $includeLoader
     */
    public function parseContent(string $content, string $baselineRelativePath, ?Closure $includeLoader = null): ToolDebtSummary
    {
        return $this->parseYamlContent($content, [], $baselineRelativePath);
    }

    /**
     * @param list<string> $workspaceRoots
     */
    private function parseYamlContent(string $content, array $workspaceRoots, string $sourceLabel): ToolDebtSummary
    {
        $decoded = $this->decodeYaml($content, $sourceLabel);
        if ($decoded === null) {
            return new ToolDebtSummary(total: 0, items: []);
        }

        $total = 0;
        $items = [];

        foreach (self::SECTION_KEYS as $sectionKey) {
            $skipViolations = $this->extractSkipViolations($decoded, $sectionKey, $sourceLabel);
            if ($skipViolations === null) {
                continue;
            }

            $this->accumulateSkipViolations($skipViolations, $workspaceRoots, $sourceLabel, $total, $items);
        }

        ksort($items);

        return new ToolDebtSummary(total: $total, items: $items);
    }

    /**
     * @return ?array<array-key, mixed>
     */
    private function decodeYaml(string $content, string $sourceLabel): ?array
    {
        $content = TextHelper::stripUtf8Bom($content);

        try {
            $decoded = Yaml::parse($content);
        } catch (ParseException $e) {
            throw new InvalidArgumentException(sprintf('Invalid YAML in Deptrac baseline "%s": %s', $sourceLabel, $e->getMessage()), 0, $e);
        }

        if ($decoded === null) {
            return null;
        }

        if (!is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
            throw new InvalidArgumentException(sprintf('Deptrac baseline "%s" must decode to a YAML map.', $sourceLabel));
        }

        return $decoded;
    }

    /**
     * @param array<array-key, mixed> $decoded
     *
     * @return ?array<array-key, mixed>
     */
    private function extractSkipViolations(array $decoded, string $sectionKey, string $sourceLabel): ?array
    {
        $section = $decoded[$sectionKey] ?? null;
        if ($section === null) {
            return null;
        }

        if (!is_array($section)) {
            throw new InvalidArgumentException(sprintf('Deptrac baseline "%s" must have a "%s" map.', $sourceLabel, $sectionKey));
        }

        $skipViolations = $section['skip_violations'] ?? null;
        if ($skipViolations === null) {
            return null;
        }

        if (!is_array($skipViolations)) {
            throw new InvalidArgumentException(sprintf('Deptrac baseline "%s" must have a "skip_violations" map.', $sourceLabel));
        }

        return $skipViolations;
    }

    /**
     * @param array<array-key, mixed> $skipViolations
     * @param list<string>            $workspaceRoots
     * @param array<string, int>      $items
     */
    private function accumulateSkipViolations(
        array $skipViolations,
        array $workspaceRoots,
        string $sourceLabel,
        int &$total,
        array &$items,
    ): void {
        foreach ($skipViolations as $originFqcn => $targets) {
            $normalizedKey = $this->normalizeOriginKey($originFqcn, $workspaceRoots, $sourceLabel);

            if ($targets === null) {
                continue;
            }

            if (!is_array($targets) || !array_is_list($targets)) {
                throw new InvalidArgumentException(sprintf('Invalid target dependency list in Deptrac baseline "%s".', $sourceLabel));
            }

            $count = $this->countTargetDependencies($targets, $sourceLabel);
            if ($count > 0) {
                $total += $count;
                $items[$normalizedKey] = ($items[$normalizedKey] ?? 0) + $count;
            }
        }
    }

    /**
     * @param list<string> $workspaceRoots
     */
    private function normalizeOriginKey(int|string $originKey, array $workspaceRoots, string $sourceLabel): string
    {
        if (!is_string($originKey)) {
            throw new InvalidArgumentException(sprintf('Invalid originating class key in Deptrac baseline "%s".', $sourceLabel));
        }

        $trimmed = trim($originKey);
        $isFileToken = !str_contains($trimmed, '\\') && (str_ends_with($trimmed, '.php') || str_contains($trimmed, '/'));
        $normalized = $isFileToken
            ? $this->normalizeFileTokenPath($trimmed, $workspaceRoots)
            : ltrim($trimmed, '\\');

        if ($normalized === '' || $normalized === '.') {
            throw new InvalidArgumentException(sprintf('Invalid originating class key in Deptrac baseline "%s".', $sourceLabel));
        }

        return $normalized;
    }

    /**
     * @param list<string> $workspaceRoots
     */
    private function normalizeFileTokenPath(string $rawPath, array $workspaceRoots): string
    {
        $normalized = PathHelper::normalizePath($rawPath);

        foreach ($workspaceRoots as $root) {
            $prefix = $root . '/';
            if (str_starts_with($normalized, $prefix)) {
                return substr($normalized, strlen($prefix));
            }
        }

        return ltrim($normalized, '/');
    }

    /**
     * @param list<mixed> $targets
     */
    private function countTargetDependencies(array $targets, string $sourceLabel): int
    {
        foreach ($targets as $target) {
            if (!is_string($target) || trim($target) === '') {
                throw new InvalidArgumentException(sprintf('Invalid target dependency entry in Deptrac baseline "%s".', $sourceLabel));
            }
        }

        return count($targets);
    }
}
