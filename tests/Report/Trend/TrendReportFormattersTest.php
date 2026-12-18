<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Report\Trend;

use PHPUnit\Framework\TestCase;
use Sebb\QualityNotes\Complexity\ComplexityDistribution;
use Sebb\QualityNotes\Complexity\ComplexityProjectMetrics;
use Sebb\QualityNotes\Complexity\ComplexitySummary;
use Sebb\QualityNotes\Coverage\CoverageSummary;
use Sebb\QualityNotes\Coverage\ItemMetrics;
use Sebb\QualityNotes\Debt\DebtSummary;
use Sebb\QualityNotes\Debt\ToolDebtSummary;
use Sebb\QualityNotes\Git\HistoryEntry;
use Sebb\QualityNotes\Report\Trend\HtmlTrendFormatter;
use Sebb\QualityNotes\Report\Trend\MermaidTrendFormatter;
use Sebb\QualityNotes\Report\Trend\SvgLineChartRenderer;
use Sebb\QualityNotes\Report\Trend\TrendPoint;
use Sebb\QualityNotes\Report\Trend\TrendReportBuilder;
use Sebb\QualityNotes\Report\Trend\TrendSeries;
use Sebb\QualityNotes\Snapshot\QualitySnapshot;
use Sebb\QualityNotes\Types\TypeBucket;
use Sebb\QualityNotes\Types\TypeCoverageMetrics;
use Sebb\QualityNotes\Types\TypeCoverageSummary;

final class TrendReportFormattersTest extends TestCase
{
    public function testBuildsChronologicalMultiMetricHtmlAndMermaidReports(): void
    {
        // Entries arrive newest-first from GitNotesStorage::getHistory()
        $entries = [
            new HistoryEntry(
                commitSha: '3333333333333333333333333333333333333333',
                shortSha: '3333333',
                subject: 'Third <script>commit</script>',
                committedAt: '2026-12-03',
                snapshot: new QualitySnapshot(
                    coverage: new CoverageSummary(new ItemMetrics(100, 90, maxCrap: 12.0)),
                    complexity: new ComplexitySummary(new ComplexityProjectMetrics(
                        2,
                        2,
                        6,
                        60,
                        new ComplexityDistribution(18, 3.0, 6),
                        new ComplexityDistribution(12, 2.0, 5),
                    )),
                    types: new TypeCoverageSummary(new TypeCoverageMetrics(
                        20,
                        20,
                        new TypeBucket(10, 10, mixed: 1),
                        new TypeBucket(10, 10, mixed: 0),
                        new TypeBucket(0, 0, mixed: 0),
                        new TypeBucket(0, 0, mixed: 0),
                        mixed: 1,
                    )),
                    debt: new DebtSummary(tools: ['phpstan' => new ToolDebtSummary(total: 2)]),
                ),
            ),
            new HistoryEntry(
                commitSha: '2222222222222222222222222222222222222222',
                shortSha: '2222222',
                subject: 'Second unannotated commit',
                committedAt: '2026-12-02',
                snapshot: null,
            ),
            new HistoryEntry(
                commitSha: '1111111111111111111111111111111111111111',
                shortSha: '1111111',
                subject: 'First commit',
                committedAt: '2026-12-01',
                snapshot: new QualitySnapshot(
                    coverage: new CoverageSummary(new ItemMetrics(100, 80, maxCrap: 18.0)),
                    complexity: new ComplexitySummary(new ComplexityProjectMetrics(
                        2,
                        2,
                        5,
                        50,
                        new ComplexityDistribution(20, 4.0, 8),
                        new ComplexityDistribution(15, 3.0, 7),
                    )),
                    types: new TypeCoverageSummary(new TypeCoverageMetrics(
                        18,
                        20,
                        new TypeBucket(8, 10, mixed: 3),
                        new TypeBucket(10, 10, mixed: 0),
                        new TypeBucket(0, 0, mixed: 0),
                        new TypeBucket(0, 0, mixed: 0),
                        mixed: 3,
                    )),
                    debt: new DebtSummary(tools: ['phpstan' => new ToolDebtSummary(total: 5)]),
                ),
            ),
        ];

        $report = (new TrendReportBuilder())->build($entries, 'main', 'Custom <Title>');

        // Chronological order: oldest-first
        self::assertSame(['1111111', '2222222', '3333333'], array_map(static fn ($p): string => $p->shortSha, $report->points));
        self::assertTrue($report->hasAnyMetrics());
        self::assertCount(7, $report->kpis);
        self::assertSame('90.00%', $report->kpis[0]->latestDisplay);
        self::assertSame('+10.00%', $report->kpis[0]->deltaDisplay);
        self::assertSame('good', $report->kpis[0]->trendClass);

        $html = (new HtmlTrendFormatter(new SvgLineChartRenderer()))->format($report);
        self::assertStringContainsString('Custom &lt;Title&gt;', $html);
        self::assertStringContainsString('Third &lt;script&gt;commit&lt;/script&gt;', $html);
        self::assertStringNotContainsString('<script>', $html);
        self::assertStringNotContainsString('https://', $html);
        self::assertStringContainsString('prefers-color-scheme: dark', $html);
        self::assertStringContainsString('<title>1111111 (2026-12-01): Coverage = 80.00</title>', $html);
        self::assertStringContainsString('Test Coverage (%)', $html);
        self::assertStringContainsString('Cognitive Complexity', $html);
        self::assertStringContainsString('Cyclomatic Complexity', $html);
        self::assertStringContainsString('Max CRAP', $html);
        self::assertStringContainsString('Type Coverage (%)', $html);
        self::assertStringContainsString('Explicit mixed Declarations', $html);
        self::assertStringContainsString('Baseline Debt', $html);
        self::assertStringContainsString('>2026-12-01</text>', $html);

        $mermaid = (new MermaidTrendFormatter())->format($report);
        self::assertStringContainsString('# Custom <Title>', $mermaid);
        self::assertStringContainsString('```mermaid', $mermaid);
        self::assertStringContainsString('xychart-beta', $mermaid);
        self::assertStringContainsString('plotColorPalette: "#16a34a"', $mermaid);
        self::assertStringContainsString('plotColorPalette: "#dc2626, #f97316"', $mermaid);
        // Unannotated commit 2222222 is skipped in Mermaid blocks (no null gaps)
        self::assertStringContainsString('x-axis ["2026-12-01", "2026-12-03"]', $mermaid);
        self::assertStringContainsString('line "Coverage" [80.00, 90.00]', $mermaid);
        self::assertStringContainsString('line "Max" [7, 5]', $mermaid);
        self::assertStringContainsString('line "Avg" [3.00, 2.00]', $mermaid);
        self::assertStringContainsString('bar "Explicit mixed" [3, 1]', $mermaid);
    }

    public function testBreaksPolylinesAcrossNullGapsRendersIsolatedPointsAndHidesAbsentSections(): void
    {
        $entries = [
            new HistoryEntry('444', '4444444', 'C4', '2026-12-04', new QualitySnapshot(
                coverage: new CoverageSummary(new ItemMetrics(10, 9)),
            )),
            new HistoryEntry('333', '3333333', 'C3', '2026-12-03', null),
            new HistoryEntry('222', '2222222', 'C2', '2026-12-02', new QualitySnapshot(
                coverage: new CoverageSummary(new ItemMetrics(10, 8)),
                debt: new DebtSummary(tools: ['phpstan' => new ToolDebtSummary(total: 4)]),
            )),
            new HistoryEntry('111', '1111111', 'C1', '2026-12-01', new QualitySnapshot(
                coverage: new CoverageSummary(new ItemMetrics(10, 7)),
            )),
        ];

        $report = (new TrendReportBuilder())->build($entries, 'HEAD');
        self::assertTrue($report->hasCoverage);
        self::assertFalse($report->hasComplexity);
        self::assertFalse($report->hasCrap);
        self::assertFalse($report->hasTypes);
        self::assertFalse($report->hasMixed);
        self::assertTrue($report->hasDebt);

        $html = (new HtmlTrendFormatter(new SvgLineChartRenderer()))->format($report);
        self::assertStringNotContainsString('Cognitive Complexity', $html);
        self::assertStringNotContainsString('Type Coverage (%)', $html);
        // Single isolated debt point renders a <circle> marker and single-point KPI badge
        self::assertStringContainsString('single point', $html);
        self::assertStringContainsString('<title>2222222 (2026-12-02): Total Debt = 4</title>', $html);
        // Coverage has 1 polyline for [C1, C2] (only 2 coordinate pairs) and breaks at C3 (leaving C4 as an isolated marker at x=740.0)
        self::assertSame(1, substr_count($html, '<polyline '));
        self::assertSame(1, preg_match('/<polyline[^>]*points="([^"]+)"/', $html, $polyMatch));
        self::assertCount(2, explode(' ', $polyMatch[1] ?? ''));
        self::assertStringContainsString('<circle cx="740.0"', $html);
        self::assertStringNotContainsString('<title>3333333', $html);
        self::assertStringContainsString('class="chart-grid-line"', $html);
    }

    public function testHandlesEmptyOrUnannotatedHistory(): void
    {
        $report = (new TrendReportBuilder())->build([], 'main..HEAD');
        self::assertFalse($report->hasAnyMetrics());

        $html = (new HtmlTrendFormatter(new SvgLineChartRenderer()))->format($report);
        self::assertStringContainsString('No recorded quality metrics found for this revision range.', $html);

        $mermaid = (new MermaidTrendFormatter())->format($report);
        self::assertStringContainsString('*No recorded quality metrics found for this revision range.*', $mermaid);
    }

    public function testCoversNeutralBadTrendsSingleCommitAndEightCommitAxisThinning(): void
    {
        // 8 commits: coverage flat (neutral 0.00%), debt regressed (bad +3), >6 commits triggers X-axis label thinning
        $entries = [];
        for ($i = 8; $i >= 1; --$i) {
            $entries[] = new HistoryEntry(
                commitSha: str_repeat((string) $i, 40),
                shortSha: str_repeat((string) $i, 7),
                subject: 'Commit ' . $i,
                committedAt: sprintf('2026-12-%02d', $i),
                snapshot: new QualitySnapshot(
                    coverage: new CoverageSummary(new ItemMetrics(10, 8)),
                    debt: new DebtSummary(tools: ['phpstan' => new ToolDebtSummary(total: $i === 1 ? 2 : 5)]),
                ),
            );
        }

        $report = (new TrendReportBuilder())->build($entries, 'main');
        self::assertSame('0.00%', $report->kpis[0]->deltaDisplay);
        self::assertSame('neutral', $report->kpis[0]->trendClass);
        self::assertSame('+3', $report->kpis[1]->deltaDisplay);
        self::assertSame('bad', $report->kpis[1]->trendClass);

        $html = (new HtmlTrendFormatter(new SvgLineChartRenderer()))->format($report);
        self::assertStringContainsString('kpi-neutral', $html);
        self::assertStringContainsString('kpi-bad', $html);

        // 10 commits: switches Mermaid X-axis from categorical dates to numeric commit range
        $tenEntries = [];
        for ($i = 10; $i >= 1; --$i) {
            $tenEntries[] = new HistoryEntry(
                commitSha: str_repeat(dechex($i), 40),
                shortSha: str_repeat(dechex($i), 7),
                subject: 'Commit ' . $i,
                committedAt: sprintf('2026-12-%02d', $i),
                snapshot: new QualitySnapshot(
                    coverage: new CoverageSummary(new ItemMetrics(10, 8)),
                ),
            );
        }
        $tenMermaid = (new MermaidTrendFormatter())->format((new TrendReportBuilder())->build($tenEntries, 'main'));
        self::assertStringContainsString('x-axis "Commits (2026-12-01 → 2026-12-10)" 1 --> 10', $tenMermaid);

        // Single commit exercises xForIndex($count <= 1) and Mermaid bar fallback
        $singleReport = (new TrendReportBuilder())->build([$entries[0]], 'HEAD');
        $singleHtml = (new HtmlTrendFormatter(new SvgLineChartRenderer()))->format($singleReport);
        self::assertStringContainsString('<circle ', $singleHtml);
        $singleMermaid = (new MermaidTrendFormatter())->format($singleReport);
        self::assertStringContainsString('bar "Coverage" [80.00]', $singleMermaid);
    }

    public function testSvgRendererGeometryEdgeCasesAndNonFiniteFiltering(): void
    {
        $renderer = new SvgLineChartRenderer();

        // 0 commits & all-null series
        self::assertStringContainsString('<svg ', $renderer->render('Empty', '', [], [new TrendSeries('S', '#000', [])]));

        $p1 = new TrendPoint('111', '1111111', '2026-12-01', 'A', null, null, null, null, null, null, null, null, null);
        $p2 = new TrendPoint('222', '2222222', '2026-12-02', 'B', null, null, null, null, null, null, null, null, null);
        $allNullSvg = $renderer->render('Nulls', '', [$p1, $p2], [new TrendSeries('S', '#000', [null, null])]);
        self::assertStringNotContainsString('<polyline ', $allNullSvg);
        self::assertStringNotContainsString('<circle ', $allNullSvg);

        // Negative series: cy must stay inside plot area [36, 210], and normal labels keep min padLeft=54
        $negSvg = $renderer->render('Neg', '', [$p1, $p2], [new TrendSeries('S', '#000', [-5.0, -4.0])]);
        self::assertStringContainsString('<text x="54" y="20" class="chart-title">Neg</text>', $negSvg);
        self::assertSame(2, preg_match_all('/cy="([^"]+)"/', $negSvg, $cyMatches));
        foreach ($cyMatches[1] as $cy) {
            self::assertGreaterThanOrEqual(36.0, (float) $cy);
            self::assertLessThanOrEqual(210.0, (float) $cy);
        }

        // Flat huge-magnitude (1e20) series must not divide by zero and caps dynamic padLeft at 160
        $hugeSvg = $renderer->render('Huge', '', [$p1, $p2], [new TrendSeries('S', '#000', [1e20, 1e20])]);
        self::assertStringContainsString('<polyline ', $hugeSvg);
        self::assertStringContainsString('<text x="160" y="20" class="chart-title">Huge</text>', $hugeSvg);

        // Medium-wide labels (e.g. 12345680.1 -> 10 chars => 10*7 + 6 + 8 = 84 > 54) expand padLeft dynamically
        $wideSvg = $renderer->render('Wide', '', [$p1, $p2], [new TrendSeries('S', '#000', [12345678.0, 12345679.0])]);
        self::assertStringContainsString('<text x="84" y="20" class="chart-title">Wide</text>', $wideSvg);

        // Non-finite INF/NAN values are filtered out in TrendReportBuilder, SvgLineChartRenderer, and MermaidTrendFormatter
        $infSvg = $renderer->render('NonFinite', '', [$p1, $p2], [new TrendSeries('S', '#000', [INF, NAN])]);
        self::assertStringNotContainsString('INF', $infSvg);
        self::assertStringNotContainsString('NaN', $infSvg);

        $nonFiniteEntries = [
            new HistoryEntry('222', '2222222', 'B', '2026-12-02', new QualitySnapshot(
                coverage: new CoverageSummary(new ItemMetrics(10, 9, maxCrap: INF)),
            )),
            new HistoryEntry('111', '1111111', 'A', '2026-12-01', new QualitySnapshot(
                coverage: new CoverageSummary(new ItemMetrics(10, 8, maxCrap: 10.0)),
            )),
        ];
        $filteredReport = (new TrendReportBuilder())->build($nonFiniteEntries, 'main');
        self::assertNull($filteredReport->points[1]->maxCrap);
        $filteredMermaid = (new MermaidTrendFormatter())->format($filteredReport);
        self::assertStringNotContainsString('INF', $filteredMermaid);
    }

    public function testFormattingIsIndependentOfNumericLocale(): void
    {
        $previous = setlocale(LC_NUMERIC, '0');
        setlocale(LC_NUMERIC, 'fr_FR.UTF-8', 'fr_FR.utf8', 'de_DE.UTF-8', 'C');

        try {
            $entries = [
                new HistoryEntry('222', '2222222', 'B', '2026-12-02', new QualitySnapshot(
                    coverage: new CoverageSummary(new ItemMetrics(200, 161, maxCrap: 12.34)),
                )),
                new HistoryEntry('111', '1111111', 'A', '2026-12-01', new QualitySnapshot(
                    coverage: new CoverageSummary(new ItemMetrics(200, 151, maxCrap: 10.25)),
                )),
            ];
            $report = (new TrendReportBuilder())->build($entries, 'main');
            $mermaid = (new MermaidTrendFormatter())->format($report);
            self::assertStringContainsString('line "Coverage" [75.50, 80.50]', $mermaid);
            self::assertStringContainsString('line "Max CRAP" [10.25, 12.34]', $mermaid);

            $html = (new HtmlTrendFormatter(new SvgLineChartRenderer()))->format($report);
            self::assertStringContainsString('75.50%', $html);
            self::assertStringContainsString('80.50%', $html);
        } finally {
            if (is_string($previous)) {
                setlocale(LC_NUMERIC, $previous);
            }
        }
    }
}
