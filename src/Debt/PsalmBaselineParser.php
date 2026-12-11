<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Debt;

use Closure;
use InvalidArgumentException;
use Sebb\QualityNotes\Support\PathHelper;
use Sebb\QualityNotes\Support\TextHelper;
use SimpleXMLElement;

final readonly class PsalmBaselineParser implements BaselineParserInterface
{
    public const string TOOL_SLUG = 'psalm';

    public function toolSlug(): string
    {
        return self::TOOL_SLUG;
    }

    public function parseFile(string $filePath, ?string $workspaceRoot = null): ToolDebtSummary
    {
        $content = is_file($filePath) ? @file_get_contents($filePath) : false;
        if ($content === false) {
            throw new InvalidArgumentException(sprintf('Psalm baseline file "%s" does not exist or is not readable.', $filePath));
        }

        return $this->parseXmlContent($content, PathHelper::resolveWorkspaceRoots($workspaceRoot), $filePath);
    }

    /**
     * @param ?Closure(string): ?string $includeLoader
     */
    public function parseContent(string $content, string $baselineRelativePath, ?Closure $includeLoader = null): ToolDebtSummary
    {
        return $this->parseXmlContent($content, [], $baselineRelativePath);
    }

    /**
     * @param list<string> $workspaceRoots
     */
    private function parseXmlContent(string $content, array $workspaceRoots, string $sourceLabel): ToolDebtSummary
    {
        $xml = $this->loadXml($content, $sourceLabel);

        $total = 0;
        $items = [];

        foreach ($xml->file as $fileNode) {
            $rawSrc = isset($fileNode['src']) ? trim((string) $fileNode['src']) : '';
            if ($rawSrc === '') {
                throw new InvalidArgumentException(sprintf('Psalm baseline "%s" contains a <file> element without a valid "src" attribute.', $sourceLabel));
            }

            $normalizedPath = $this->resolveItemPath($rawSrc, $workspaceRoots);
            $fileCount = $this->countFileOccurrences($fileNode, $sourceLabel);
            $total += $fileCount;

            if ($fileCount > 0) {
                $items[$normalizedPath] = ($items[$normalizedPath] ?? 0) + $fileCount;
            }
        }

        ksort($items);

        return new ToolDebtSummary(total: $total, items: $items);
    }

    private function loadXml(string $content, string $sourceLabel): SimpleXMLElement
    {
        $content = TextHelper::stripUtf8Bom($content);

        $previousUseErrors = libxml_use_internal_errors(true);
        try {
            $xml = simplexml_load_string($content, SimpleXMLElement::class, LIBXML_NONET);
            if (!$xml instanceof SimpleXMLElement) {
                throw new InvalidArgumentException(sprintf('Invalid XML in Psalm baseline "%s".', $sourceLabel));
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previousUseErrors);
        }

        if ($xml->getName() !== 'files') {
            throw new InvalidArgumentException(sprintf('Psalm baseline "%s" must have a root <files> element.', $sourceLabel));
        }

        return $xml;
    }

    private function countFileOccurrences(SimpleXMLElement $fileNode, string $sourceLabel): int
    {
        $count = 0;
        foreach ($fileNode->children() as $issueNode) {
            $count += $this->countIssueOccurrences($issueNode, $sourceLabel);
        }

        return $count;
    }

    private function countIssueOccurrences(SimpleXMLElement $issueNode, string $sourceLabel): int
    {
        if (isset($issueNode['occurrences'])) {
            $rawOccurrences = trim((string) $issueNode['occurrences']);
            $normalized = preg_match('/^\d+$/', $rawOccurrences) === 1
                ? (ltrim($rawOccurrences, '0') ?: '0')
                : null;
            $parsed = $normalized !== null ? (int) $normalized : null;
            if ($parsed === null || (string) $parsed !== $normalized) {
                throw new InvalidArgumentException(sprintf('Invalid "occurrences" attribute "%s" in Psalm baseline "%s": expected a non-negative integer.', $rawOccurrences, $sourceLabel));
            }

            return $parsed;
        }

        return count($issueNode->code);
    }

    /**
     * @param list<string> $workspaceRoots
     */
    private function resolveItemPath(string $rawSrc, array $workspaceRoots): string
    {
        $normalized = PathHelper::normalizePath($rawSrc);

        foreach ($workspaceRoots as $root) {
            $prefix = $root . '/';
            if (str_starts_with($normalized, $prefix)) {
                return substr($normalized, strlen($prefix));
            }
        }

        return $normalized;
    }
}
