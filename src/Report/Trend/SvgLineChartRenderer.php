<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Report\Trend;

final readonly class SvgLineChartRenderer
{
    private const int WIDTH = 760;
    private const int HEIGHT = 250;
    private const int PAD_LEFT = 54;
    private const int PAD_RIGHT = 20;
    private const int PAD_TOP = 36;
    private const int PAD_BOTTOM = 40;

    /**
     * @param list<TrendPoint>  $points
     * @param list<TrendSeries> $seriesList
     */
    public function render(
        string $title,
        string $unit,
        array $points,
        array $seriesList,
        ?float $fixedMin = null,
        ?float $fixedMax = null,
    ): string {
        [$yMin, $yMax] = $this->resolveYBounds($seriesList, $fixedMin, $fixedMax);
        $plotWidth = self::WIDTH - self::PAD_LEFT - self::PAD_RIGHT;
        $plotHeight = self::HEIGHT - self::PAD_TOP - self::PAD_BOTTOM;
        $count = count($points);

        $parts = [
            sprintf(
                '<svg class="chart-svg" viewBox="0 0 %d %d" role="img" aria-label="%s">',
                self::WIDTH,
                self::HEIGHT,
                $this->escape($title),
            ),
            sprintf('<text x="%d" y="20" class="chart-title">%s</text>', self::PAD_LEFT, $this->escape($title)),
            $this->renderLegend($seriesList),
            $this->renderGridAndYAxis($yMin, $yMax, $unit, $plotWidth, $plotHeight),
            $this->renderXAxisLabels($points, $count, $plotWidth),
        ];

        foreach ($seriesList as $series) {
            $parts[] = $this->renderSeries($series, $points, $yMin, $yMax, $plotWidth, $plotHeight);
        }

        $parts[] = '</svg>';

        return implode("\n", array_filter($parts, static fn (string $s): bool => $s !== ''));
    }

    /**
     * @param list<TrendSeries> $seriesList
     *
     * @return array{float, float}
     */
    private function resolveYBounds(array $seriesList, ?float $fixedMin, ?float $fixedMax): array
    {
        $values = $this->collectFiniteValues($seriesList);
        $min = $values !== [] ? min($values) : null;
        $max = $values !== [] ? max($values) : null;

        $lo = $fixedMin ?? (($min !== null && $min < 0.0) ? $min - 1.0 : max(0.0, ($min ?? 0.0) - 1.0));
        $hi = $fixedMax ?? (($max ?? 10.0) + 1.0);
        $hi = max($hi, $lo + max(1.0, abs($lo) * 1e-6));

        return [$lo, $hi];
    }

    /**
     * @param list<TrendSeries> $seriesList
     *
     * @return list<float>
     */
    private function collectFiniteValues(array $seriesList): array
    {
        $values = [];
        foreach ($seriesList as $series) {
            foreach ($series->values as $value) {
                if ($value !== null && (!is_float($value) || is_finite($value))) {
                    $values[] = (float) $value;
                }
            }
        }

        return $values;
    }

    /**
     * @param list<TrendSeries> $seriesList
     */
    private function renderLegend(array $seriesList): string
    {
        if (count($seriesList) <= 1) {
            return '';
        }

        $items = [];
        $x = self::WIDTH - self::PAD_RIGHT;
        foreach (array_reverse($seriesList) as $series) {
            $textWidth = strlen($series->label) * 7 + 22;
            $x -= $textWidth;
            $dash = $series->dashed ? ' stroke-dasharray="4 3"' : '';
            $items[] = sprintf(
                '<line x1="%d" y1="16" x2="%d" y2="16" stroke="%s" stroke-width="2.5"%s />'
                . '<text x="%d" y="20" class="chart-legend">%s</text>',
                $x,
                $x + 14,
                $this->escape($series->color),
                $dash,
                $x + 18,
                $this->escape($series->label),
            );
        }

        return implode('', $items);
    }

    private function renderGridAndYAxis(float $yMin, float $yMax, string $unit, int $plotWidth, int $plotHeight): string
    {
        $lines = [];
        $ticks = 4;
        for ($i = 0; $i <= $ticks; ++$i) {
            $ratio = $i / $ticks;
            $y = self::PAD_TOP + $plotHeight * (1.0 - $ratio);
            $val = $yMin + ($yMax - $yMin) * $ratio;
            $label = $this->formatAxisValue($val) . $unit;

            $lines[] = sprintf(
                '<line x1="%d" y1="%.1F" x2="%d" y2="%.1F" class="chart-grid-line" />',
                self::PAD_LEFT,
                $y,
                self::PAD_LEFT + $plotWidth,
                $y,
            );
            $lines[] = sprintf(
                '<text x="%d" y="%.1F" text-anchor="end" class="chart-axis">%s</text>',
                self::PAD_LEFT - 6,
                $y + 4.0,
                $this->escape($label),
            );
        }

        return implode('', $lines);
    }

    /**
     * @param list<TrendPoint> $points
     */
    private function renderXAxisLabels(array $points, int $count, int $plotWidth): string
    {
        $maxLabels = 6;
        $step = max(1, (int) ceil($count / $maxLabels));
        $y = self::HEIGHT - 12;
        $labels = [];

        for ($i = 0; $i < $count; ++$i) {
            if ($i % $step !== 0 && $i !== $count - 1) {
                continue;
            }
            $x = $this->xForIndex($i, $count, $plotWidth);
            $labels[] = sprintf(
                '<text x="%.1F" y="%d" text-anchor="middle" class="chart-axis">%s</text>',
                $x,
                $y,
                $this->escape($points[$i]->shortSha),
            );
        }

        return implode('', $labels);
    }

    /**
     * @param list<TrendPoint> $points
     */
    private function renderSeries(
        TrendSeries $series,
        array $points,
        float $yMin,
        float $yMax,
        int $plotWidth,
        int $plotHeight,
    ): string {
        $count = count($points);
        $segments = [];
        $currentSegment = [];
        $markers = [];

        for ($i = 0; $i < $count; ++$i) {
            $value = $series->values[$i] ?? null;
            if ($value === null || (is_float($value) && !is_finite($value))) {
                $segments = $this->flushSegment($segments, $currentSegment);
                $currentSegment = [];
                continue;
            }

            $x = $this->xForIndex($i, $count, $plotWidth);
            $y = $this->yForValue((float) $value, $yMin, $yMax, $plotHeight);
            $currentSegment[] = sprintf('%.1F,%.1F', $x, $y);
            $markers[] = $this->renderMarker($x, $y, $series, $points[$i], $value);
        }

        $segments = $this->flushSegment($segments, $currentSegment);
        $dashAttr = $series->dashed ? ' stroke-dasharray="5 4"' : '';
        $polylines = array_map(
            fn (string $pts): string => sprintf(
                '<polyline fill="none" stroke="%s" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"%s points="%s" />',
                $this->escape($series->color),
                $dashAttr,
                $pts,
            ),
            $segments,
        );

        return implode('', $polylines) . implode('', $markers);
    }

    /**
     * @param list<string> $segments
     * @param list<string> $currentSegment
     *
     * @return list<string>
     */
    private function flushSegment(array $segments, array $currentSegment): array
    {
        if (count($currentSegment) >= 2) {
            $segments[] = implode(' ', $currentSegment);
        }

        return $segments;
    }

    private function renderMarker(
        float $x,
        float $y,
        TrendSeries $series,
        TrendPoint $point,
        int|float $value,
    ): string {
        $formattedValue = is_int($value) ? (string) $value : sprintf('%.2F', $value);
        $tooltip = sprintf('%s (%s): %s = %s', $point->shortSha, $point->committedAt, $series->label, $formattedValue);

        return sprintf(
            '<circle cx="%.1F" cy="%.1F" r="3.8" fill="%s" class="chart-dot"><title>%s</title></circle>',
            $x,
            $y,
            $this->escape($series->color),
            $this->escape($tooltip),
        );
    }

    private function xForIndex(int $index, int $count, int $plotWidth): float
    {
        if ($count <= 1) {
            return self::PAD_LEFT + $plotWidth / 2.0;
        }

        return self::PAD_LEFT + ($index / ($count - 1)) * $plotWidth;
    }

    private function yForValue(float $value, float $yMin, float $yMax, int $plotHeight): float
    {
        $ratio = ($value - $yMin) / ($yMax - $yMin);

        return self::PAD_TOP + $plotHeight * (1.0 - $ratio);
    }

    private function formatAxisValue(float $value): string
    {
        $rounded = round($value, 1);

        return abs($rounded - round($rounded)) < 0.05
            ? sprintf('%.0F', round($rounded))
            : sprintf('%.1F', $rounded);
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
