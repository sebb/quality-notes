<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Snapshot;

use InvalidArgumentException;
use Sebb\QualityNotes\Analysis\SourceAnalyzer;
use Sebb\QualityNotes\Coverage\CloverParser;
use Sebb\QualityNotes\Debt\BaselineDebtCollector;
use Sebb\QualityNotes\Support\PathHelper;

final readonly class SnapshotAssembler
{
    public function __construct(
        private CloverParser $parser,
        private SourceAnalyzer $sourceAnalyzer,
        private BaselineDebtCollector $baselineDebtCollector,
    ) {
    }

    /**
     * @param list<string>                $source
     * @param array<string, list<string>> $baselinesByTool
     */
    public function collect(
        ?string $clover,
        array $source,
        ?string $workspace = null,
        ?string $cloverRoot = null,
        array $baselinesByTool = [],
    ): QualitySnapshot {
        $this->assertValidInputs($clover, $source, $baselinesByTool, $cloverRoot);

        $coverage = $clover !== null ? $this->parser->parseFile($clover, $cloverRoot ?? $workspace) : null;
        $analysis = $source !== [] ? $this->sourceAnalyzer->analyze($source, $workspace) : null;
        $debt = $this->baselineDebtCollector->collectFromFiles($baselinesByTool, $workspace);
        $metadata = ($analysis->metadata ?? new SourceMetadata())
            ->merge($coverage->metadata ?? new SourceMetadata());

        return new QualitySnapshot(
            coverage: $coverage,
            complexity: $analysis?->complexity,
            types: $analysis?->types,
            debt: $debt,
            metadata: $metadata,
        );
    }

    /**
     * @param list<string>                $source
     * @param array<string, list<string>> $baselinesByTool
     */
    private function assertValidInputs(
        ?string $clover,
        array $source,
        array $baselinesByTool,
        ?string $cloverRoot,
    ): void {
        if ($clover === null && $source === [] && !$this->hasBaselines($baselinesByTool)) {
            throw new InvalidArgumentException('No metric inputs provided. Specify at least one collector option (e.g. --clover=coverage.xml, --source=src, --phpstan-baseline=phpstan-baseline.neon, --psalm-baseline=psalm-baseline.xml, or --deptrac-baseline=deptrac.baseline.yaml).');
        }

        if ($cloverRoot !== null && !PathHelper::isAbsolute($cloverRoot)) {
            throw new InvalidArgumentException(sprintf('The --clover-root option "%s" must be an absolute path.', $cloverRoot));
        }
    }

    /**
     * @param array<string, list<string>> $baselinesByTool
     */
    private function hasBaselines(array $baselinesByTool): bool
    {
        return array_any($baselinesByTool, static fn (array $paths): bool => $paths !== []);
    }
}
