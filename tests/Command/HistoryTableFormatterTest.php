<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Command;

use PHPUnit\Framework\TestCase;
use Sebb\QualityNotes\Command\HistoryTableFormatter;
use Sebb\QualityNotes\Command\HistoryTimeline;
use Sebb\QualityNotes\Command\HistoryTimelineEntry;
use Sebb\QualityNotes\Complexity\ComplexityDistribution;
use Sebb\QualityNotes\Complexity\ComplexityProjectMetrics;
use Sebb\QualityNotes\Complexity\ComplexitySummary;
use Sebb\QualityNotes\Coverage\CoverageSummary;
use Sebb\QualityNotes\Coverage\ItemMetrics;
use Sebb\QualityNotes\Debt\DebtSummary;
use Sebb\QualityNotes\Debt\ToolDebtSummary;
use Sebb\QualityNotes\Git\HistoryEntry;
use Sebb\QualityNotes\Snapshot\QualitySnapshot;
use Sebb\QualityNotes\Types\TypeBucket;
use Sebb\QualityNotes\Types\TypeCoverageMetrics;
use Sebb\QualityNotes\Types\TypeCoverageSummary;
use Symfony\Component\Console\Output\BufferedOutput;

final class HistoryTableFormatterTest extends TestCase
{
    public function testRenderCoverageOnlyTableUsesDeltaHeaderAndFormatsDeltas(): void
    {
        $formatter = new HistoryTableFormatter();
        $output = new BufferedOutput();

        $prevCov = new CoverageSummary(new ItemMetrics(100, 80));
        $currCov = new CoverageSummary(new ItemMetrics(100, 85));

        $timeline = new HistoryTimeline(
            rows: [
                new HistoryTimelineEntry(
                    new HistoryEntry('aaaa111', 'aaaa111', 'Improved', '2026-01-02', new QualitySnapshot(coverage: $currCov)),
                    previousCoverage: $prevCov,
                ),
                new HistoryTimelineEntry(
                    new HistoryEntry('bbbb222', 'bbbb222', 'No note', '2026-01-01', null),
                ),
            ],
            hasCoverage: true,
            hasComplexity: false,
            hasTypes: false,
            hasDebt: false,
        );

        $formatter->render($timeline, $output);
        $rendered = $output->fetch();

        self::assertStringContainsString('| Commit', $rendered);
        self::assertStringContainsString('| Delta', $rendered);
        self::assertStringNotContainsString('Test Δ', $rendered);
        self::assertStringContainsString('85.00%', $rendered);
        self::assertStringContainsString('+5.00%', $rendered);
        self::assertStringContainsString('85/100', $rendered);
        self::assertStringContainsString('N/A', $rendered);
    }

    public function testRenderMultiMetricTableFormatsMixedAndDebtMatchingToolDeltas(): void
    {
        $formatter = new HistoryTableFormatter();
        $output = new BufferedOutput();

        $complexityPrev = new ComplexitySummary(new ComplexityProjectMetrics(
            1,
            1,
            2,
            20,
            new ComplexityDistribution(4, 2.0, 3),
            new ComplexityDistribution(6, 3.0, 4),
        ));
        $complexityCurr = new ComplexitySummary(new ComplexityProjectMetrics(
            1,
            1,
            2,
            20,
            new ComplexityDistribution(4, 2.0, 3),
            new ComplexityDistribution(6, 3.0, 4),
        ));

        $typesPrev = new TypeCoverageSummary(new TypeCoverageMetrics(
            8,
            10,
            new TypeBucket(8, 10),
            new TypeBucket(0, 0),
            new TypeBucket(0, 0),
            new TypeBucket(0, 0),
        ));
        $typesCurr = new TypeCoverageSummary(new TypeCoverageMetrics(
            7,
            10,
            new TypeBucket(7, 10, mixed: 2),
            new TypeBucket(0, 0),
            new TypeBucket(0, 0),
            new TypeBucket(0, 0),
            mixed: 2,
        ));

        $debtPrevMulti = new DebtSummary(tools: [
            'phpstan' => new ToolDebtSummary(total: 10),
            'psalm' => new ToolDebtSummary(total: 8),
        ]);
        $debtCurrSingle = new DebtSummary(tools: ['phpstan' => new ToolDebtSummary(total: 7)]);
        $debtDisjoint = new DebtSummary(tools: ['deptrac' => new ToolDebtSummary(total: 3)]);

        $timeline = new HistoryTimeline(
            rows: [
                new HistoryTimelineEntry(
                    new HistoryEntry('cccc333', 'cccc333', 'Regressed types and improved debt', '2026-01-03', new QualitySnapshot(
                        coverage: new CoverageSummary(new ItemMetrics(10, 8)),
                        complexity: $complexityCurr,
                        types: $typesCurr,
                        debt: $debtCurrSingle,
                    )),
                    previousCoverage: new CoverageSummary(new ItemMetrics(10, 8)),
                    previousComplexity: $complexityPrev,
                    previousTypes: $typesPrev,
                    previousDebt: $debtPrevMulti,
                ),
                new HistoryTimelineEntry(
                    new HistoryEntry('dddd444', 'dddd444', 'Disjoint debt', '2026-01-02', new QualitySnapshot(
                        debt: $debtDisjoint,
                    )),
                    previousDebt: $debtPrevMulti,
                ),
            ],
            hasCoverage: true,
            hasComplexity: true,
            hasTypes: true,
            hasDebt: true,
        );

        $formatter->render($timeline, $output);
        $rendered = $output->fetch();

        self::assertStringContainsString('Test Δ', $rendered);
        self::assertStringContainsString('Cognitive (Max/Avg)', $rendered);
        self::assertStringContainsString('Cog Δ', $rendered);
        self::assertStringContainsString('Types Δ', $rendered);
        self::assertStringContainsString('Debt Δ', $rendered);
        self::assertStringContainsString('70.00% (2 mixed)', $rendered);
        self::assertStringContainsString('-10.00%', $rendered);
        self::assertStringContainsString('4 / 3.00', $rendered);
        self::assertStringContainsString('-3', $rendered);
        self::assertStringContainsString('0.00%', $rendered);
    }
}
