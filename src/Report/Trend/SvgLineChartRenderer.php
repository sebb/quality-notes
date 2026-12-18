<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Report\Trend;

final readonly class SvgLineChartRenderer
{
    private const int WIDTH = 760;
    private const int HEIGHT = 250;
    private const int MIN_PAD_LEFT = 54;
    private const int MAX_PAD_LEFT = 160;
    private const int PAD_RIGHT = 20;
    private const int PAD_TOP = 36;
    private const int PAD_BOTTOM = 40;

    private const int TITLE_Y = 20;

    private const int LEGEND_LINE_Y = 16;
    private const int LEGEND_TEXT_Y = 20;
    private const int LEGEND_CHAR_WIDTH = 7;
    private const int LEGEND_ITEM_PADDING = 22;
    private const int LEGEND_SWATCH_WIDTH = 14;
    private const int LEGEND_LABEL_OFFSET = 18;
    private const float LEGEND_STROKE_WIDTH = 2.5;
    private const string LEGEND_DASH_ARRAY = '4 3';

    private const int Y_AXIS_TICKS = 4;
    private const int Y_AXIS_LABEL_GAP = 6;
    private const float Y_AXIS_LABEL_BASELINE_OFFSET = 4.0;
    private const int Y_AXIS_CHAR_WIDTH = 7;
    private const int Y_AXIS_OUTER_MARGIN = 8;

    private const int X_AXIS_MAX_LABELS = 6;
    private const int X_AXIS_BOTTOM_OFFSET = 12;

    private const float SERIES_STROKE_WIDTH = 2.2;
    private const string SERIES_DASH_ARRAY = '5 4';
    private const float MARKER_RADIUS = 3.8;

    private const float DEFAULT_Y_MAX = 10.0;
    private const float Y_BOUNDS_PADDING = 1.0;
    private const float MIN_Y_SPAN_RELATIVE = 1e-6;
    private const float INTEGER_SNAP_THRESHOLD = 0.05;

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
        $yTicks = $this->buildYAxisTicks($yMin, $yMax, $unit);
        $padLeft = $this->computePadLeft($yTicks);
        $plotWidth = self::WIDTH - $padLeft - self::PAD_RIGHT;
        $plotHeight = self::HEIGHT - self::PAD_TOP - self::PAD_BOTTOM;
        $count = count($points);

        $parts = [
            sprintf(
                '<svg class="chart-svg" viewBox="0 0 %d %d" role="img" aria-label="%s">',
                self::WIDTH,
                self::HEIGHT,
                $this->escape($title),
            ),
            sprintf('<text x="%d" y="%d" class="chart-title">%s</text>', $padLeft, self::TITLE_Y, $this->escape($title)),
            $this->renderLegend($seriesList),
            $this->renderGridAndYAxis($yTicks, $padLeft, $plotWidth, $plotHeight),
            $this->renderXAxisLabels($points, $count, $padLeft, $plotWidth),
        ];

        foreach ($seriesList as $series) {
            $parts[] = $this->renderSeries($series, $points, $yMin, $yMax, $padLeft, $plotWidth, $plotHeight);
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

        $lo = $fixedMin ?? (($min !== null && $min < 0.0)
            ? $min - self::Y_BOUNDS_PADDING
            : max(0.0, ($min ?? 0.0) - self::Y_BOUNDS_PADDING));
        $hi = $fixedMax ?? (($max ?? self::DEFAULT_Y_MAX) + self::Y_BOUNDS_PADDING);
        $hi = max($hi, $lo + max(self::Y_BOUNDS_PADDING, abs($lo) * self::MIN_Y_SPAN_RELATIVE));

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
            $textWidth = strlen($series->label) * self::LEGEND_CHAR_WIDTH + self::LEGEND_ITEM_PADDING;
            $x -= $textWidth;
            $dash = $series->dashed ? sprintf(' stroke-dasharray="%s"', self::LEGEND_DASH_ARRAY) : '';
            $items[] = sprintf(
                '<line x1="%d" y1="%d" x2="%d" y2="%d" stroke="%s" stroke-width="%.1F"%s />'
                . '<text x="%d" y="%d" class="chart-legend">%s</text>',
                $x,
                self::LEGEND_LINE_Y,
                $x + self::LEGEND_SWATCH_WIDTH,
                self::LEGEND_LINE_Y,
                $this->escape($series->color),
                self::LEGEND_STROKE_WIDTH,
                $dash,
                $x + self::LEGEND_LABEL_OFFSET,
                self::LEGEND_TEXT_Y,
                $this->escape($series->label),
            );
        }

        return implode('', $items);
    }

    /**
     * @return non-empty-list<array{ratio: float, label: string}>
     */
    private function buildYAxisTicks(float $yMin, float $yMax, string $unit): array
    {
        $ticks = [];
        for ($i = 0; $i <= self::Y_AXIS_TICKS; ++$i) {
            $ratio = $i / self::Y_AXIS_TICKS;
            $val = $yMin + ($yMax - $yMin) * $ratio;
            $ticks[] = [
                'ratio' => $ratio,
                'label' => $this->formatAxisValue($val) . $unit,
            ];
        }

        return $ticks;
    }

    /**
     * @param non-empty-list<array{ratio: float, label: string}> $yTicks
     */
    private function computePadLeft(array $yTicks): int
    {
        $maxLen = max(array_map(static fn (array $tick): int => strlen($tick['label']), $yTicks));

        return max(
            self::MIN_PAD_LEFT,
            min(self::MAX_PAD_LEFT, $maxLen * self::Y_AXIS_CHAR_WIDTH + self::Y_AXIS_LABEL_GAP + self::Y_AXIS_OUTER_MARGIN),
        );
    }

    /**
     * @param non-empty-list<array{ratio: float, label: string}> $yTicks
     */
    private function renderGridAndYAxis(array $yTicks, int $padLeft, int $plotWidth, int $plotHeight): string
    {
        $lines = [];
        foreach ($yTicks as $tick) {
            $y = self::PAD_TOP + $plotHeight * (1.0 - $tick['ratio']);

            $lines[] = sprintf(
                '<line x1="%d" y1="%.1F" x2="%d" y2="%.1F" class="chart-grid-line" />',
                $padLeft,
                $y,
                $padLeft + $plotWidth,
                $y,
            );
            $lines[] = sprintf(
                '<text x="%d" y="%.1F" text-anchor="end" class="chart-axis">%s</text>',
                $padLeft - self::Y_AXIS_LABEL_GAP,
                $y + self::Y_AXIS_LABEL_BASELINE_OFFSET,
                $this->escape($tick['label']),
            );
        }

        return implode('', $lines);
    }

    /**
     * @param list<TrendPoint> $points
     */
    private function renderXAxisLabels(array $points, int $count, int $padLeft, int $plotWidth): string
    {
        $step = max(1, (int) ceil($count / self::X_AXIS_MAX_LABELS));
        $y = self::HEIGHT - self::X_AXIS_BOTTOM_OFFSET;
        $labels = [];

        for ($i = 0; $i < $count; ++$i) {
            if ($i % $step !== 0 && $i !== $count - 1) {
                continue;
            }
            $x = $this->xForIndex($i, $count, $padLeft, $plotWidth);
            $labels[] = sprintf(
                '<text x="%.1F" y="%d" text-anchor="middle" class="chart-axis">%s</text>',
                $x,
                $y,
                $this->escape($points[$i]->committedAt),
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
        int $padLeft,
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

            $x = $this->xForIndex($i, $count, $padLeft, $plotWidth);
            $y = $this->yForValue((float) $value, $yMin, $yMax, $plotHeight);
            $currentSegment[] = sprintf('%.1F,%.1F', $x, $y);
            $markers[] = $this->renderMarker($x, $y, $series, $points[$i], $value);
        }

        $segments = $this->flushSegment($segments, $currentSegment);
        $dashAttr = $series->dashed ? sprintf(' stroke-dasharray="%s"', self::SERIES_DASH_ARRAY) : '';
        $polylines = array_map(
            fn (string $pts): string => sprintf(
                '<polyline fill="none" stroke="%s" stroke-width="%.1F" stroke-linecap="round" stroke-linejoin="round"%s points="%s" />',
                $this->escape($series->color),
                self::SERIES_STROKE_WIDTH,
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
            '<circle cx="%.1F" cy="%.1F" r="%.1F" fill="%s" class="chart-dot"><title>%s</title></circle>',
            $x,
            $y,
            self::MARKER_RADIUS,
            $this->escape($series->color),
            $this->escape($tooltip),
        );
    }

    private function xForIndex(int $index, int $count, int $padLeft, int $plotWidth): float
    {
        if ($count <= 1) {
            return $padLeft + $plotWidth / 2.0;
        }

        return $padLeft + ($index / ($count - 1)) * $plotWidth;
    }

    private function yForValue(float $value, float $yMin, float $yMax, int $plotHeight): float
    {
        $ratio = ($value - $yMin) / ($yMax - $yMin);

        return self::PAD_TOP + $plotHeight * (1.0 - $ratio);
    }

    private function formatAxisValue(float $value): string
    {
        $rounded = round($value, 1);

        return abs($rounded - round($rounded)) < self::INTEGER_SNAP_THRESHOLD
            ? sprintf('%.0F', round($rounded))
            : sprintf('%.1F', $rounded);
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
