<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Analysis;

use InvalidArgumentException;
use PhpParser\Error;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use RuntimeException;
use Sebb\QualityNotes\Complexity\ComplexityItemMetrics;
use Sebb\QualityNotes\Complexity\ComplexitySummary;
use Sebb\QualityNotes\Snapshot\ItemLocation;
use Sebb\QualityNotes\Snapshot\MethodHotspot;
use Sebb\QualityNotes\Snapshot\SourceMetadata;
use Sebb\QualityNotes\Support\PathHelper;
use Sebb\QualityNotes\Types\TypeBucket;
use Sebb\QualityNotes\Types\TypeCoverageMetrics;
use Sebb\QualityNotes\Types\TypeCoverageSummary;

final readonly class SourceAnalyzer
{
    private PhpFileCollector $fileCollector;
    private NclocCounter $nclocCounter;

    public function __construct(
        private CyclomaticComplexityCalculator $cyclomaticCalculator,
        private CognitiveComplexityCalculator $cognitiveCalculator,
        private TypeCoverageCalculator $typeCoverageCalculator,
        NodeFinder $nodeFinder,
        private Parser $parser,
        ?PhpFileCollector $fileCollector = null,
        ?NclocCounter $nclocCounter = null,
    ) {
        unset($nodeFinder);
        $this->fileCollector = $fileCollector ?? new PhpFileCollector();
        $this->nclocCounter = $nclocCounter ?? new NclocCounter();
    }

    /**
     * @param list<string> $paths
     */
    public function analyze(array $paths, ?string $workspaceRoot = null): AnalysisResult
    {
        if ($paths === []) {
            throw new InvalidArgumentException('At least one source path must be provided.');
        }

        $rootPrefixes = $this->resolveRootPrefixes($workspaceRoot);
        $files = $this->fileCollector->collect($paths, $workspaceRoot);

        $fileCount = 0;
        $classCount = 0;
        $projectAcc = new ComplexityAccumulator();
        /** @var array<string, ComplexityAccumulator> $complexityAccum */
        $complexityAccum = [];
        /** @var array<string, TypeBucket> $typeItems */
        $typeItems = [];
        /** @var array<string, ItemLocation> $itemLocations */
        $itemLocations = [];
        /** @var list<MethodHotspot> $cognitiveHotspots */
        $cognitiveHotspots = [];
        $projectTypes = TypeCoverageMetrics::empty();

        foreach ($files as $filePath) {
            $code = $this->readFile($filePath);
            $ast = $this->parseFile($code, $filePath);
            ++$fileCount;

            $ncloc = $this->nclocCounter->count($code);
            $fileVisitor = new FileAnalysisVisitor($this->cyclomaticCalculator, $this->cognitiveCalculator, $ncloc);
            $typeVisitor = $this->typeCoverageCalculator->createVisitor();

            $traverser = new NodeTraverser();
            $traverser->addVisitor(new NameResolver());
            $traverser->addVisitor($fileVisitor);
            $traverser->addVisitor($typeVisitor);
            $traverser->traverse($ast);

            $classCount += $fileVisitor->getClassCount();

            $relativePath = $this->resolveRelativePath($filePath, $rootPrefixes);
            $key = $fileVisitor->resolveItemKey($relativePath);
            $itemLocations[$key] ??= new ItemLocation($relativePath, $fileVisitor->getClassStartLine());

            $fileAcc = $fileVisitor->getAccumulator();
            $projectAcc = $projectAcc->add($fileAcc);
            array_push($cognitiveHotspots, ...$fileVisitor->getHotspots($key, $relativePath));

            if ($fileAcc->methods > 0 || $fileAcc->ncloc > 0) {
                $complexityAccum[$key] = ($complexityAccum[$key] ?? new ComplexityAccumulator())->add($fileAcc);
            }

            $fileTypes = $typeVisitor->toMetrics();
            $projectTypes = $projectTypes->add($fileTypes);

            if ($fileTypes->total > 0) {
                $fileBucket = new TypeBucket($fileTypes->typed, $fileTypes->total, mixed: $fileTypes->mixed);
                $typeItems[$key] = isset($typeItems[$key])
                    ? $typeItems[$key]->add($fileBucket)
                    : $fileBucket;
            }
        }

        $complexitySummary = new ComplexitySummary(
            project: $projectAcc->toProjectMetrics($fileCount, $classCount),
            items: $this->buildComplexityItems($complexityAccum),
        );

        ksort($typeItems);

        return new AnalysisResult(
            complexity: $complexitySummary,
            types: new TypeCoverageSummary(
                project: $projectTypes,
                items: $typeItems,
            ),
            metadata: new SourceMetadata(
                itemLocations: $itemLocations,
                cognitiveHotspots: $cognitiveHotspots,
            ),
        );
    }

    private function readFile(string $filePath): string
    {
        $code = @file_get_contents($filePath);
        if ($code === false) {
            throw new RuntimeException(sprintf('Failed to read PHP source file "%s".', $filePath));
        }

        return $code;
    }

    /**
     * @param array<string, ComplexityAccumulator> $complexityAccum
     *
     * @return array<string, ComplexityItemMetrics>
     */
    private function buildComplexityItems(array $complexityAccum): array
    {
        $items = array_map(
            static fn (ComplexityAccumulator $acc): ComplexityItemMetrics => $acc->toItemMetrics(),
            $complexityAccum,
        );

        ksort($items);

        return $items;
    }

    /**
     * @return list<Stmt>
     */
    private function parseFile(string $code, string $filePath): array
    {
        try {
            $stmts = $this->parser->parse($code);
        } catch (Error $e) {
            throw new RuntimeException(sprintf('Failed to parse PHP file "%s": %s', $filePath, $e->getMessage()), 0, $e);
        }

        if ($stmts === null) {
            throw new RuntimeException(sprintf('Failed to parse PHP file "%s".', $filePath));
        }

        return array_values($stmts);
    }

    /**
     * @return list<string>
     */
    private function resolveRootPrefixes(?string $workspaceRoot): array
    {
        if ($workspaceRoot === null || $workspaceRoot === '') {
            return [];
        }

        $prefixes = [];
        foreach (PathHelper::resolveWorkspaceRoots($workspaceRoot) as $root) {
            $prefixes[] = $root . '/';
        }

        $rawNormalized = rtrim(str_replace('\\', '/', $workspaceRoot), '/');
        $rawPrefix = $rawNormalized . '/';
        if (!in_array($rawPrefix, $prefixes, true)) {
            $prefixes[] = $rawPrefix;
        }

        return $prefixes;
    }

    /**
     * @param list<string> $rootPrefixes
     */
    private function resolveRelativePath(string $filePath, array $rootPrefixes): string
    {
        $normalizedPath = str_replace('\\', '/', $filePath);
        foreach ($rootPrefixes as $prefix) {
            if (str_starts_with($normalizedPath, $prefix)) {
                return substr($normalizedPath, strlen($prefix));
            }
        }

        return $normalizedPath;
    }
}
