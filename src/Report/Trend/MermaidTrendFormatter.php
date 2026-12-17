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
                ['line', static fn (TrendPoint $p): ?float => $p->coveragePercentage],
            ], fixedRange: [0.0, 100.0]);
        }

        if ($report->hasComplexity) {
            $blocks[] = $this->renderChart('Cognitive Complexity (max & avg)', 'Complexity', $points, [
                ['line', static fn (TrendPoint $p): ?int => $p->cognitiveMax],
                ['line', static fn (TrendPoint $p): ?float => $p->cognitiveAvg],
            ]);
            $blocks[] = $this->renderChart('Cyclomatic Complexity (max & avg)', 'Complexity', $points, [
                ['line', static fn (TrendPoint $p): ?int => $p->cyclomaticMax],
                ['line', static fn (TrendPoint $p): ?float => $p->cyclomaticAvg],
            ]);
        }

        if ($report->hasCrap) {
            $blocks[] = $this->renderChart('Max CRAP', 'CRAP', $points, [
                ['line', static fn (TrendPoint $p): ?float => $p->maxCrap],
            ]);
        }

        if ($report->hasTypes) {
            $blocks[] = $this->renderChart('Type Coverage (%)', 'Typed %', $points, [
                ['line', static fn (TrendPoint $p): ?float => $p->typeCoveragePercentage],
            ], fixedRange: [0.0, 100.0]);
        }

        if ($report->hasMixed) {
            $blocks[] = $this->renderChart('Explicit mixed Declarations', 'Count', $points, [
                ['bar', static fn (TrendPoint $p): ?int => $p->explicitMixed],
            ]);
        }

        if ($report->hasDebt) {
            $blocks[] = $this->renderChart('Baseline Debt', 'Items', $points, [
                ['bar', static fn (TrendPoint $p): ?int => $p->debtTotal],
            ]);
        }

        return array_values(array_filter($blocks, static fn (string $b): bool => $b !== ''));
    }

    /**
     * @param list<TrendPoint>                                            $points
     * @param list<array{string, callable(TrendPoint): (int|float|null)}> $seriesDefs
     * @param ?array{float, float}                                        $fixedRange
     */
    private function renderChart(
        string $title,
        string $yLabel,
        array $points,
        array $seriesDefs,
        ?array $fixedRange = null,
    ): string {
        $filtered = $this->filterPoints($points, $seriesDefs);
        if ($filtered === []) {
            return '';
        }

        $xLabels = array_map(static fn (TrendPoint $p): string => '"' . $p->shortSha . '"', $filtered);
        $yRange = $this->resolveYAxisRange($filtered, $seriesDefs, $fixedRange);

        $chartLines = [
            '```mermaid',
            'xychart-beta',
            sprintf('    title "%s"', $this->escapeQuotes($title)),
            sprintf('    x-axis [%s]', implode(', ', $xLabels)),
            sprintf('    y-axis "%s" %s', $this->escapeQuotes($yLabel), $yRange),
        ];

        foreach ($seriesDefs as [$kind, $extractor]) {
            $values = array_map(
                static fn (TrendPoint $p): string => self::formatValue($extractor($p)),
                $filtered,
            );
            $chartLines[] = sprintf('    %s [%s]', $kind, implode(', ', $values));
        }

        $chartLines[] = '```';

        return implode("\n", $chartLines);
    }

    /**
     * @param list<TrendPoint>                                            $points
     * @param list<array{string, callable(TrendPoint): (int|float|null)}> $seriesDefs
     *
     * @return list<TrendPoint>
     */
    private function filterPoints(array $points, array $seriesDefs): array
    {
        return array_values(array_filter(
            $points,
            static fn (TrendPoint $point): bool => array_all(
                $seriesDefs,
                static fn (array $def): bool => $def[1]($point) !== null,
            ),
        ));
    }

    /**
     * @param list<TrendPoint>                                            $points
     * @param list<array{string, callable(TrendPoint): (int|float|null)}> $seriesDefs
     * @param ?array{float, float}                                        $fixedRange
     */
    private function resolveYAxisRange(array $points, array $seriesDefs, ?array $fixedRange): string
    {
        if ($fixedRange !== null) {
            return sprintf('%.0f --> %.0f', $fixedRange[0], $fixedRange[1]);
        }

        $max = 0.0;
        foreach ($points as $point) {
            foreach ($seriesDefs as [$kind, $extractor]) {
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
        if ($value === null) {
            return '0';
        }

        return is_int($value) ? (string) $value : sprintf('%.2f', $value);
    }

    private function escapeQuotes(string $value): string
    {
        return str_replace('"', '\"', $value);
    }
}
