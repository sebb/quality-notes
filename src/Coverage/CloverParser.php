<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Coverage;

use InvalidArgumentException;
use LibXMLError;
use Sebb\QualityNotes\Snapshot\ItemLocation;
use Sebb\QualityNotes\Snapshot\MethodHotspot;
use Sebb\QualityNotes\Snapshot\SourceMetadata;
use Sebb\QualityNotes\Support\PathHelper;
use SimpleXMLElement;

final readonly class CloverParser
{
    public function parseFile(string $cloverFilePath, ?string $workspaceRoot = null): CoverageSummary
    {
        if (!is_file($cloverFilePath)) {
            throw new InvalidArgumentException(sprintf('Clover XML file "%s" does not exist or is not readable.', $cloverFilePath));
        }

        $contents = @file_get_contents($cloverFilePath);
        if ($contents === false) {
            throw new InvalidArgumentException(sprintf('Clover XML file "%s" does not exist or is not readable.', $cloverFilePath));
        }

        return $this->parseXml($contents, $workspaceRoot);
    }

    public function parseXml(string $xmlContent, ?string $workspaceRoot = null): CoverageSummary
    {
        $xml = $this->loadXml($xmlContent);

        $projectMetricsNode = $xml->project->metrics;
        $projectStatements = (int) $projectMetricsNode['statements'];
        $projectCovered = (int) $projectMetricsNode['coveredstatements'];

        $rootPrefixes = PathHelper::resolveWorkspaceRootPrefixes($workspaceRoot);

        $items = [];
        $itemLocations = [];
        $crapHotspots = [];
        $projectMaxCrap = null;
        $projectCrapHotspots = null;
        $fileNodes = $xml->xpath('//file') ?: [];

        foreach ($fileNodes as $fileNode) {
            $relativePath = $this->resolveRelativePath($fileNode, $rootPrefixes);
            $key = $this->resolveItemKey($fileNode, $relativePath);
            $extracted = $this->extractFileItem($fileNode, $key, $relativePath);
            if ($extracted === null) {
                continue;
            }

            [$metrics, $fileHotspots] = $extracted;

            if ($metrics->maxCrap !== null) {
                $projectMaxCrap = max($projectMaxCrap ?? $metrics->maxCrap, $metrics->maxCrap);
                $projectCrapHotspots = ($projectCrapHotspots ?? 0) + ($metrics->crapHotspots ?? 0);
            }

            $itemLocations[$key] ??= new ItemLocation($relativePath, 1);
            array_push($crapHotspots, ...$fileHotspots);
            $items[$key] = isset($items[$key])
                ? $items[$key]->add($metrics)
                : $metrics;
        }

        ksort($items);

        return new CoverageSummary(
            project: new ItemMetrics(
                statements: $projectStatements,
                covered: $projectCovered,
                maxCrap: $projectMaxCrap,
                crapHotspots: $projectCrapHotspots,
            ),
            items: $items,
            metadata: new SourceMetadata(
                itemLocations: $itemLocations,
                crapHotspots: $crapHotspots,
            ),
        );
    }

    private function loadXml(string $xmlContent): SimpleXMLElement
    {
        $previousUseErrors = libxml_use_internal_errors(true);
        libxml_clear_errors();
        try {
            $xml = simplexml_load_string($xmlContent, SimpleXMLElement::class, LIBXML_NONET | LIBXML_COMPACT);
            if (!$xml instanceof SimpleXMLElement) {
                throw new InvalidArgumentException($this->formatXmlErrorMessage(libxml_get_errors()));
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previousUseErrors);
        }

        if (!isset($xml->project->metrics)) {
            throw new InvalidArgumentException('Clover XML is missing <project><metrics> element.');
        }

        return $xml;
    }

    /**
     * @param list<LibXMLError> $errors
     */
    private function formatXmlErrorMessage(array $errors): string
    {
        if ($errors === []) {
            return 'Invalid Clover XML content.';
        }

        $details = array_map(
            static fn (LibXMLError $error): string => sprintf('%s (line %d, column %d)', trim($error->message), $error->line, $error->column),
            $errors,
        );

        return sprintf('Invalid Clover XML content. %s', implode('; ', $details));
    }

    /**
     * @return ?array{ItemMetrics, list<MethodHotspot>}
     */
    private function extractFileItem(SimpleXMLElement $fileNode, string $itemKey, string $relativePath): ?array
    {
        if (!isset($fileNode->metrics)) {
            return null;
        }

        $statements = (int) $fileNode->metrics['statements'];
        if ($statements === 0) {
            return null;
        }

        [$maxCrap, $hotspots, $methodHotspots] = $this->extractCrapMetrics($fileNode, $itemKey, $relativePath);

        return [
            new ItemMetrics(
                statements: $statements,
                covered: (int) $fileNode->metrics['coveredstatements'],
                maxCrap: $maxCrap,
                crapHotspots: $hotspots,
            ),
            $methodHotspots,
        ];
    }

    /**
     * @return array{?float, ?int, list<MethodHotspot>}
     */
    private function extractCrapMetrics(SimpleXMLElement $fileNode, string $itemKey, string $relativePath): array
    {
        $maxCrap = null;
        $hotspots = 0;
        $methodHotspots = [];

        foreach ($fileNode->line as $lineNode) {
            $crap = $this->extractMethodCrap($lineNode);
            if ($crap === null) {
                continue;
            }

            $maxCrap = $maxCrap === null ? $crap : max($maxCrap, $crap);
            if ($crap <= ItemMetrics::CRAP_HOTSPOT_THRESHOLD) {
                continue;
            }

            ++$hotspots;
            $methodHotspots[] = $this->buildMethodHotspot($lineNode, $itemKey, $relativePath, $crap);
        }

        return $maxCrap !== null ? [$maxCrap, $hotspots, $methodHotspots] : [null, null, []];
    }

    private function extractMethodCrap(SimpleXMLElement $lineNode): ?float
    {
        if ((string) $lineNode['type'] !== 'method') {
            return null;
        }

        $rawCrap = trim((string) $lineNode['crap']);
        if ($rawCrap === '' || !is_numeric($rawCrap)) {
            return null;
        }

        $crapValue = (float) $rawCrap;
        if (!is_finite($crapValue)) {
            return null;
        }

        return round($crapValue, 2);
    }

    private function buildMethodHotspot(SimpleXMLElement $lineNode, string $itemKey, string $relativePath, float $crap): MethodHotspot
    {
        $methodName = trim((string) $lineNode['name']);

        return new MethodHotspot(
            itemKey: $itemKey,
            methodName: $methodName !== '' ? $methodName : 'method',
            path: $relativePath,
            line: max(1, (int) $lineNode['num']),
            value: $crap,
        );
    }

    private function resolveItemKey(SimpleXMLElement $fileNode, string $relativePath): string
    {
        $namedClasses = [];
        foreach ($fileNode->class as $classNode) {
            $name = ltrim(trim((string) $classNode['name']), '\\');
            if ($name === '' || str_contains($name, '@anonymous') || str_contains($name, "\0")) {
                continue;
            }

            $namedClasses[] = $name;
        }

        if (count($namedClasses) === 1) {
            return $namedClasses[0];
        }

        return $relativePath;
    }

    /**
     * @param list<string> $rootPrefixes
     */
    private function resolveRelativePath(SimpleXMLElement $fileNode, array $rootPrefixes): string
    {
        $filePath = str_replace('\\', '/', (string) $fileNode['name']);
        if ($filePath !== '') {
            $filePath = PathHelper::normalizePath($filePath);
        }

        foreach ($rootPrefixes as $prefix) {
            if (str_starts_with($filePath, $prefix)) {
                return substr($filePath, strlen($prefix));
            }
        }

        return $filePath;
    }
}
