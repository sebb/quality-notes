<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Snapshot;

use InvalidArgumentException;
use Sebb\QualityNotes\Analysis\SourceAnalyzer;
use Sebb\QualityNotes\Coverage\CloverParser;
use Sebb\QualityNotes\Debt\DebtSummary;
use Sebb\QualityNotes\Debt\PhpStanBaselineParser;
use Sebb\QualityNotes\Support\PathHelper;

final readonly class SnapshotAssembler
{
    public function __construct(
        private CloverParser $parser,
        private SourceAnalyzer $sourceAnalyzer,
        private PhpStanBaselineParser $phpStanBaselineParser,
    ) {
    }

    /**
     * @param list<string> $source
     * @param list<string> $phpStanBaselines
     */
    public function collect(
        ?string $clover,
        array $source,
        ?string $workspace = null,
        ?string $cloverRoot = null,
        array $phpStanBaselines = [],
    ): QualitySnapshot {
        $this->assertValidInputs($clover, $source, $phpStanBaselines, $cloverRoot);

        $coverage = $clover !== null ? $this->parser->parseFile($clover, $cloverRoot ?? $workspace) : null;
        $analysis = $source !== [] ? $this->sourceAnalyzer->analyze($source, $workspace) : null;
        $debt = $this->collectDebt($phpStanBaselines, $workspace);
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
     * @param list<string> $source
     * @param list<string> $phpStanBaselines
     */
    private function assertValidInputs(?string $clover, array $source, array $phpStanBaselines, ?string $cloverRoot): void
    {
        if ($clover === null && $source === [] && $phpStanBaselines === []) {
            throw new InvalidArgumentException('No metric inputs provided. Specify at least one collector option (e.g. --clover=coverage.xml, --source=src, or --phpstan-baseline=phpstan-baseline.neon).');
        }

        if ($cloverRoot !== null && !PathHelper::isAbsolute($cloverRoot)) {
            throw new InvalidArgumentException(sprintf('The --clover-root option "%s" must be an absolute path.', $cloverRoot));
        }
    }

    /**
     * @param list<string> $phpStanBaselines
     */
    private function collectDebt(array $phpStanBaselines, ?string $workspace): ?DebtSummary
    {
        if ($phpStanBaselines === []) {
            return null;
        }

        $phpStanSummary = null;
        foreach ($phpStanBaselines as $baselinePath) {
            $parsed = $this->phpStanBaselineParser->parseFile($baselinePath, $workspace);
            $phpStanSummary = $phpStanSummary === null ? $parsed : $phpStanSummary->add($parsed);
        }

        return new DebtSummary(tools: [
            $this->phpStanBaselineParser->toolSlug() => $phpStanSummary,
        ]);
    }
}
