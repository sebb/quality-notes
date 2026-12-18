<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Report\Trend;

final readonly class HtmlTrendFormatter
{
    private const string TEMPLATE_RELATIVE_PATH = '/templates/trend-report.html.php';

    public function __construct(
        private SvgLineChartRenderer $chartRenderer,
    ) {
    }

    public function format(TrendReport $report): string
    {
        $hasMetrics = $report->hasAnyMetrics();
        $kpis = $hasMetrics ? $report->kpis : [];
        $charts = $hasMetrics ? $this->buildCharts($report) : [];
        $historyRows = $hasMetrics ? $this->buildHistoryRows($report->points) : [];

        return $this->renderTemplate(
            $report->title,
            $report->revisionRange,
            count($report->points),
            $hasMetrics,
            $kpis,
            $charts,
            $historyRows,
        );
    }

    /**
     * @return list<string>
     */
    private function buildCharts(TrendReport $report): array
    {
        $points = $report->points;
        $charts = [];

        if ($report->hasCoverage) {
            $charts[] = $this->chartRenderer->render('Test Coverage (%)', '%', $points, [
                new TrendSeries('Coverage', '#16a34a', $this->pluckFloat($points, static fn (TrendPoint $p): ?float => $p->coveragePercentage)),
            ], 0.0, 100.0);
        }

        if ($report->hasComplexity) {
            $charts[] = $this->chartRenderer->render('Cognitive Complexity', '', $points, [
                new TrendSeries('Max', '#dc2626', $this->pluckInt($points, static fn (TrendPoint $p): ?int => $p->cognitiveMax)),
                new TrendSeries('Avg', '#f97316', $this->pluckFloat($points, static fn (TrendPoint $p): ?float => $p->cognitiveAvg), dashed: true),
            ]);
            $charts[] = $this->chartRenderer->render('Cyclomatic Complexity', '', $points, [
                new TrendSeries('Max', '#7c3aed', $this->pluckInt($points, static fn (TrendPoint $p): ?int => $p->cyclomaticMax)),
                new TrendSeries('Avg', '#a855f7', $this->pluckFloat($points, static fn (TrendPoint $p): ?float => $p->cyclomaticAvg), dashed: true),
            ]);
        }

        if ($report->hasCrap) {
            $charts[] = $this->chartRenderer->render('Max CRAP', '', $points, [
                new TrendSeries('Max CRAP', '#ca8a04', $this->pluckFloat($points, static fn (TrendPoint $p): ?float => $p->maxCrap)),
            ]);
        }

        if ($report->hasTypes) {
            $charts[] = $this->chartRenderer->render('Type Coverage (%)', '%', $points, [
                new TrendSeries('Type Coverage', '#2563eb', $this->pluckFloat($points, static fn (TrendPoint $p): ?float => $p->typeCoveragePercentage)),
            ], 0.0, 100.0);
        }

        if ($report->hasMixed) {
            $charts[] = $this->chartRenderer->render('Explicit mixed Declarations', '', $points, [
                new TrendSeries('Explicit mixed', '#db2777', $this->pluckInt($points, static fn (TrendPoint $p): ?int => $p->explicitMixed)),
            ]);
        }

        if ($report->hasDebt) {
            $charts[] = $this->chartRenderer->render('Baseline Debt', '', $points, [
                new TrendSeries('Total Debt', '#0d9488', $this->pluckInt($points, static fn (TrendPoint $p): ?int => $p->debtTotal)),
            ]);
        }

        return $charts;
    }

    /**
     * @param list<TrendPoint> $points
     *
     * @return list<array{shortSha: string, committedAt: string, subject: string, coverage: string, maxCrap: string, cognitive: string, cyclomatic: string, types: string, mixed: string, debt: string}>
     */
    private function buildHistoryRows(array $points): array
    {
        return array_map(fn (TrendPoint $point): array => [
            'shortSha' => $point->shortSha,
            'committedAt' => $point->committedAt,
            'subject' => $point->subject,
            'coverage' => $this->formatPct($point->coveragePercentage),
            'maxCrap' => $this->formatFloat($point->maxCrap),
            'cognitive' => $this->formatComplexity($point->cognitiveMax, $point->cognitiveAvg),
            'cyclomatic' => $this->formatComplexity($point->cyclomaticMax, $point->cyclomaticAvg),
            'types' => $this->formatPct($point->typeCoveragePercentage),
            'mixed' => $this->formatInt($point->explicitMixed),
            'debt' => $this->formatInt($point->debtTotal),
        ], array_reverse($points));
    }

    /**
     * @param list<TrendKpi>                                                                                                                                                                            $kpis
     * @param list<string>                                                                                                                                                                              $charts
     * @param list<array{shortSha: string, committedAt: string, subject: string, coverage: string, maxCrap: string, cognitive: string, cyclomatic: string, types: string, mixed: string, debt: string}> $historyRows
     */
    private function renderTemplate(
        string $title,
        string $revisionRange,
        int $commitCount,
        bool $hasMetrics,
        array $kpis,
        array $charts,
        array $historyRows,
    ): string {
        $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        ob_start();
        try {
            require dirname(__DIR__, 3) . self::TEMPLATE_RELATIVE_PATH;

            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }

    /**
     * @param list<TrendPoint>             $points
     * @param callable(TrendPoint): ?float $fn
     *
     * @return list<?float>
     */
    private function pluckFloat(array $points, callable $fn): array
    {
        return array_map($fn, $points);
    }

    /**
     * @param list<TrendPoint>           $points
     * @param callable(TrendPoint): ?int $fn
     *
     * @return list<?int>
     */
    private function pluckInt(array $points, callable $fn): array
    {
        return array_map($fn, $points);
    }

    private function formatPct(?float $value): string
    {
        return $value !== null ? sprintf('%.2F%%', $value) : '—';
    }

    private function formatFloat(?float $value): string
    {
        return $value !== null ? sprintf('%.2F', $value) : '—';
    }

    private function formatInt(?int $value): string
    {
        return $value !== null ? (string) $value : '—';
    }

    private function formatComplexity(?int $max, ?float $avg): string
    {
        return ($max !== null && $avg !== null) ? sprintf('%d (avg %.2F)', $max, $avg) : '—';
    }
}
