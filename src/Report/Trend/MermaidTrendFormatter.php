<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Report\Trend;

final readonly class MermaidTrendFormatter
{
    public function format(TrendReport $report): string
    {
        $lines = [
            '# ' . $report->title,
            '',
            sprintf('Range: `%s` · %d commit(s) analyzed (oldest → newest)', $report->revisionRange, count($report->points)),
        ];

        if (!$report->hasAnyMetrics()) {
            $lines[] = '';
            $lines[] = '*No recorded quality metrics found for this revision range.*';

            return implode("\n", $lines) . "\n";
        }

        $blocks = $this->buildMetricBlocks($report);
        foreach ($blocks as $block) {
            $lines[] = '';
            $lines[] = $block;
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * @return list<string>
     */
    private function buildMetricBlocks(TrendReport $report): array
    {
        $points = $report->points;
        $blocks = [];

        if ($report->hasCoverage) {
            $blocks[] = $this->renderChart('Test Coverage (%)', 'Coverage %', $points, [
                ['line', 'Coverage', static fn (TrendPoint $p): ?float => $p->coveragePercentage],
            ], fixedRange: [0.0, 100.0]);
        }

        if ($report->hasComplexity) {
            $blocks[] = $this->renderChart('Cognitive Complexity (max & avg)', 'Complexity', $points, [
                ['line', 'Max', static fn (TrendPoint $p): ?int => $p->cognitiveMax],
                ['line', 'Avg', static fn (TrendPoint $p): ?float => $p->cognitiveAvg],
            ]);
            $blocks[] = $this->renderChart('Cyclomatic Complexity (max & avg)', 'Complexity', $points, [
                ['line', 'Max', static fn (TrendPoint $p): ?int => $p->cyclomaticMax],
                ['line', 'Avg', static fn (TrendPoint $p): ?float => $p->cyclomaticAvg],
            ]);
        }

        if ($report->hasCrap) {
            $blocks[] = $this->renderChart('Max CRAP', 'CRAP', $points, [
                ['line', 'Max CRAP', static fn (TrendPoint $p): ?float => $p->maxCrap],
            ]);
        }

        if ($report->hasTypes) {
            $blocks[] = $this->renderChart('Type Coverage (%)', 'Typed %', $points, [
                ['line', 'Type Coverage', static fn (TrendPoint $p): ?float => $p->typeCoveragePercentage],
            ], fixedRange: [0.0, 100.0]);
        }

        if ($report->hasMixed) {
            $blocks[] = $this->renderChart('Explicit mixed Declarations', 'Count', $points, [
                ['bar', 'Explicit mixed', static fn (TrendPoint $p): ?int => $p->explicitMixed],
            ]);
        }

        if ($report->hasDebt) {
            $blocks[] = $this->renderChart('Baseline Debt', 'Items', $points, [
                ['bar', 'Total Debt', static fn (TrendPoint $p): ?int => $p->debtTotal],
            ]);
        }

        return $blocks;
    }

    /**
     * @param list<TrendPoint>                                                    $points
     * @param list<array{string, string, callable(TrendPoint): (int|float|null)}> $seriesDefs
     * @param ?array{float, float}                                                $fixedRange
     */
    private function renderChart(
        string $title,
        string $yLabel,
        array $points,
        array $seriesDefs,
        ?array $fixedRange = null,
    ): string {
        $filtered = $this->filterPoints($points, $seriesDefs);
        $xLabels = array_map(static fn (TrendPoint $p): string => '"' . $p->shortSha . '"', $filtered);
        $yRange = $this->resolveYAxisRange($filtered, $seriesDefs, $fixedRange);

        $chartLines = [
            '```mermaid',
            'xychart-beta',
            sprintf('    title "%s"', $this->escapeQuotes($title)),
            sprintf('    x-axis [%s]', implode(', ', $xLabels)),
            sprintf('    y-axis "%s" %s', $this->escapeQuotes($yLabel), $yRange),
        ];

        $isSinglePoint = count($filtered) === 1;
        foreach ($seriesDefs as [$kind, $label, $extractor]) {
            $effectiveKind = $isSinglePoint && $kind === 'line' ? 'bar' : $kind;
            $values = array_map(
                static fn (TrendPoint $p): string => self::formatValue($extractor($p)),
                $filtered,
            );
            $chartLines[] = sprintf('    %s "%s" [%s]', $effectiveKind, $this->escapeQuotes($label), implode(', ', $values));
        }

        $chartLines[] = '```';

        return implode("\n", $chartLines);
    }

    /**
     * @param list<TrendPoint>                                                    $points
     * @param list<array{string, string, callable(TrendPoint): (int|float|null)}> $seriesDefs
     *
     * @return list<TrendPoint>
     */
    private function filterPoints(array $points, array $seriesDefs): array
    {
        return array_values(array_filter(
            $points,
            static fn (TrendPoint $point): bool => array_all(
                $seriesDefs,
                static function (array $def) use ($point): bool {
                    $val = $def[2]($point);

                    return $val !== null && (!is_float($val) || is_finite($val));
                },
            ),
        ));
    }

    /**
     * @param list<TrendPoint>                                                    $points
     * @param list<array{string, string, callable(TrendPoint): (int|float|null)}> $seriesDefs
     * @param ?array{float, float}                                                $fixedRange
     */
    private function resolveYAxisRange(array $points, array $seriesDefs, ?array $fixedRange): string
    {
        if ($fixedRange !== null) {
            return sprintf('%.0F --> %.0F', $fixedRange[0], $fixedRange[1]);
        }

        $max = 0.0;
        foreach ($points as $point) {
            foreach ($seriesDefs as [$kind, $label, $extractor]) {
                $val = $extractor($point);
                if ($val !== null) {
                    $max = max($max, (float) $val);
                }
            }
        }

        $upper = max(1, (int) ceil($max * 1.1));

        return sprintf('0 --> %d', $upper);
    }

    private static function formatValue(int|float|null $value): string
    {
        return $value === null ? '0' : (is_int($value) ? (string) $value : sprintf('%.2F', $value));
    }

    private function escapeQuotes(string $value): string
    {
        return str_replace('"', '\"', $value);
    }
}
