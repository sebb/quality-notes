<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Snapshot;

use InvalidArgumentException;
use Sebb\QualityNotes\Analysis\SourceAnalyzer;
use Sebb\QualityNotes\Coverage\CloverParser;
use Sebb\QualityNotes\Debt\BaselineParserInterface;
use Sebb\QualityNotes\Debt\DebtSummary;
use Sebb\QualityNotes\Debt\PhpStanBaselineParser;
use Sebb\QualityNotes\Debt\PsalmBaselineParser;
use Sebb\QualityNotes\Debt\ToolDebtSummary;
use Sebb\QualityNotes\Support\PathHelper;

final readonly class SnapshotAssembler
{
    public function __construct(
        private CloverParser $parser,
        private SourceAnalyzer $sourceAnalyzer,
        private PhpStanBaselineParser $phpStanBaselineParser,
        private PsalmBaselineParser $psalmBaselineParser,
    ) {
    }

    /**
     * @param list<string> $source
     * @param list<string> $phpStanBaselines
     * @param list<string> $psalmBaselines
     */
    public function collect(
        ?string $clover,
        array $source,
        ?string $workspace = null,
        ?string $cloverRoot = null,
        array $phpStanBaselines = [],
        array $psalmBaselines = [],
    ): QualitySnapshot {
        $this->assertValidInputs($clover, $source, $phpStanBaselines, $psalmBaselines, $cloverRoot);

        $coverage = $clover !== null ? $this->parser->parseFile($clover, $cloverRoot ?? $workspace) : null;
        $analysis = $source !== [] ? $this->sourceAnalyzer->analyze($source, $workspace) : null;
        $debt = $this->collectDebt($phpStanBaselines, $psalmBaselines, $workspace);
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
     * @param list<string> $psalmBaselines
     */
    private function assertValidInputs(
        ?string $clover,
        array $source,
        array $phpStanBaselines,
        array $psalmBaselines,
        ?string $cloverRoot,
    ): void {
        if ($clover === null && $source === [] && $phpStanBaselines === [] && $psalmBaselines === []) {
            throw new InvalidArgumentException('No metric inputs provided. Specify at least one collector option (e.g. --clover=coverage.xml, --source=src, --phpstan-baseline=phpstan-baseline.neon, or --psalm-baseline=psalm-baseline.xml).');
        }

        if ($cloverRoot !== null && !PathHelper::isAbsolute($cloverRoot)) {
            throw new InvalidArgumentException(sprintf('The --clover-root option "%s" must be an absolute path.', $cloverRoot));
        }
    }

    /**
     * @param list<string> $phpStanBaselines
     * @param list<string> $psalmBaselines
     */
    private function collectDebt(array $phpStanBaselines, array $psalmBaselines, ?string $workspace): ?DebtSummary
    {
        $tools = [];

        $phpStanSummary = $this->parseToolBaselines($this->phpStanBaselineParser, $phpStanBaselines, $workspace);
        if ($phpStanSummary !== null) {
            $tools[$this->phpStanBaselineParser->toolSlug()] = $phpStanSummary;
        }

        $psalmSummary = $this->parseToolBaselines($this->psalmBaselineParser, $psalmBaselines, $workspace);
        if ($psalmSummary !== null) {
            $tools[$this->psalmBaselineParser->toolSlug()] = $psalmSummary;
        }

        if ($tools === []) {
            return null;
        }

        ksort($tools);

        return new DebtSummary(tools: $tools);
    }

    /**
     * @param list<string> $paths
     */
    private function parseToolBaselines(BaselineParserInterface $parser, array $paths, ?string $workspace): ?ToolDebtSummary
    {
        if ($paths === []) {
            return null;
        }

        $combined = null;
        foreach ($paths as $baselinePath) {
            $parsed = $parser->parseFile($baselinePath, $workspace);
            $combined = $combined === null ? $parsed : $combined->add($parsed);
        }

        return $combined;
    }
}
