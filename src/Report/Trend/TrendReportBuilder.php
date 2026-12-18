<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Report\Trend;

use Sebb\QualityNotes\Git\HistoryEntry;

final readonly class TrendReportBuilder
{
    /**
     * @param list<HistoryEntry> $entries
     */
    public function build(array $entries, string $revisionRange, ?string $title = null): TrendReport
    {
        $chronological = array_reverse($entries);
        $points = array_map($this->toPoint(...), $chronological);

        $hasCoverage = $this->hasAny($points, static fn (TrendPoint $p): ?float => $p->coveragePercentage);
        $hasCrap = $this->hasAny($points, static fn (TrendPoint $p): ?float => $p->maxCrap);
        $hasComplexity = $this->hasAny($points, static fn (TrendPoint $p): ?int => $p->cognitiveMax);
        $hasTypes = $this->hasAny($points, static fn (TrendPoint $p): ?float => $p->typeCoveragePercentage);
        $hasMixed = $this->hasAny($points, static fn (TrendPoint $p): ?int => $p->explicitMixed);
        $hasDebt = $this->hasAny($points, static fn (TrendPoint $p): ?int => $p->debtTotal);

        return new TrendReport(
            title: $title ?? sprintf('Quality Trends (%s)', $revisionRange),
            revisionRange: $revisionRange,
            points: $points,
            kpis: $this->buildKpis($points),
            hasCoverage: $hasCoverage,
            hasCrap: $hasCrap,
            hasComplexity: $hasComplexity,
            hasTypes: $hasTypes,
            hasMixed: $hasMixed,
            hasDebt: $hasDebt,
        );
    }

    private function toPoint(HistoryEntry $entry): TrendPoint
    {
        $snapshot = $entry->snapshot;

        return new TrendPoint(
            commitSha: $entry->commitSha,
            shortSha: $entry->shortSha,
            committedAt: $entry->committedAt,
            subject: $entry->subject,
            coveragePercentage: self::finiteFloat($snapshot?->coverage?->project->percentage),
            maxCrap: self::finiteFloat($snapshot?->coverage?->project->maxCrap),
            cognitiveMax: $snapshot?->complexity?->project->cognitive->max,
            cognitiveAvg: self::finiteFloat($snapshot?->complexity?->project->cognitive->avg),
            cyclomaticMax: $snapshot?->complexity?->project->cyclomatic->max,
            cyclomaticAvg: self::finiteFloat($snapshot?->complexity?->project->cyclomatic->avg),
            typeCoveragePercentage: self::finiteFloat($snapshot?->types?->project->percentage),
            explicitMixed: $snapshot?->types?->project->mixed,
            debtTotal: $snapshot?->debt?->total,
        );
    }

    private static function finiteFloat(?float $value): ?float
    {
        return ($value !== null && is_finite($value)) ? $value : null;
    }

    /**
     * @param list<TrendPoint>                       $points
     * @param callable(TrendPoint): (int|float|null) $extractor
     */
    private function hasAny(array $points, callable $extractor): bool
    {
        return array_any($points, static fn (TrendPoint $point): bool => $extractor($point) !== null);
    }

    /**
     * @param list<TrendPoint> $points
     *
     * @return list<TrendKpi>
     */
    private function buildKpis(array $points): array
    {
        $specs = [
            ['Test Coverage', static fn (TrendPoint $p): ?float => $p->coveragePercentage, '%', 2, false],
            ['Max CRAP', static fn (TrendPoint $p): ?float => $p->maxCrap, '', 2, true],
            ['Cognitive Max', static fn (TrendPoint $p): ?int => $p->cognitiveMax, '', 0, true],
            ['Cyclomatic Max', static fn (TrendPoint $p): ?int => $p->cyclomaticMax, '', 0, true],
            ['Type Coverage', static fn (TrendPoint $p): ?float => $p->typeCoveragePercentage, '%', 2, false],
            ['Explicit mixed', static fn (TrendPoint $p): ?int => $p->explicitMixed, '', 0, true],
            ['Baseline Debt', static fn (TrendPoint $p): ?int => $p->debtTotal, '', 0, true],
        ];

        $kpis = [];
        foreach ($specs as [$label, $extractor, $suffix, $decimals, $lowerIsBetter]) {
            $kpi = $this->buildSingleKpi($label, $points, $extractor, $suffix, $decimals, $lowerIsBetter);
            if ($kpi !== null) {
                $kpis[] = $kpi;
            }
        }

        return $kpis;
    }

    /**
     * @param list<TrendPoint>                       $points
     * @param callable(TrendPoint): (int|float|null) $extractor
     */
    private function buildSingleKpi(
        string $label,
        array $points,
        callable $extractor,
        string $suffix,
        int $decimals,
        bool $lowerIsBetter,
    ): ?TrendKpi {
        $values = [];
        foreach ($points as $point) {
            $value = $extractor($point);
            if ($value !== null) {
                $values[] = $value;
            }
        }

        if ($values === []) {
            return null;
        }

        $first = $values[0];
        $latest = $values[count($values) - 1];
        $latestDisplay = $this->formatNumber($latest, $decimals) . $suffix;

        if (count($values) < 2) {
            return new TrendKpi($label, $latestDisplay, null, 'neutral');
        }

        $delta = round((float) $latest - (float) $first, $decimals);
        $deltaDisplay = $this->formatSignedNumber($delta, $decimals) . $suffix;
        $trendClass = $this->resolveTrendClass($delta, $lowerIsBetter);

        return new TrendKpi($label, $latestDisplay, $deltaDisplay, $trendClass);
    }

    private function formatNumber(int|float $value, int $decimals): string
    {
        return $decimals === 0 ? (string) (int) $value : sprintf('%.' . $decimals . 'F', (float) $value);
    }

    private function formatSignedNumber(float $delta, int $decimals): string
    {
        if ($delta === 0.0) {
            return $decimals === 0 ? '0' : sprintf('%.' . $decimals . 'F', 0.0);
        }

        $sign = $delta > 0.0 ? '+' : '';

        return $decimals === 0
            ? sprintf('%s%d', $sign, (int) round($delta))
            : sprintf('%s%.' . $decimals . 'F', $sign, $delta);
    }

    private function resolveTrendClass(float $delta, bool $lowerIsBetter): string
    {
        if ($delta === 0.0) {
            return 'neutral';
        }

        $isGood = $lowerIsBetter ? $delta < 0.0 : $delta > 0.0;

        return $isGood ? 'good' : 'bad';
    }
}
