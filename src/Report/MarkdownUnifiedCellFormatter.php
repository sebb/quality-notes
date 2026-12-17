<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Report;

use Sebb\QualityNotes\Complexity\ComplexityItemMetrics;
use Sebb\QualityNotes\Coverage\ItemMetrics;
use Sebb\QualityNotes\Diff\ComplexityItemDiff;
use Sebb\QualityNotes\Diff\ItemChangeType;
use Sebb\QualityNotes\Diff\ItemDiff;
use Sebb\QualityNotes\Diff\TypeCoverageItemDiff;
use Sebb\QualityNotes\Types\TypeBucket;

final readonly class MarkdownUnifiedCellFormatter
{
    public function __construct(
        private MarkdownPrimitives $primitives,
    ) {
    }

    public function formatCoverageCell(UnifiedItemRow $row, float $newFileCoverageThreshold): string
    {
        $diff = $row->coverageDiff;
        if ($diff === null) {
            return $row->currentCoverage !== null
                ? sprintf('%.2f%% (%d/%d)', $row->currentCoverage->percentage, $row->currentCoverage->covered, $row->currentCoverage->statements)
                : '—';
        }

        if ($diff->type === ItemChangeType::Removed || $diff->current === null) {
            return $diff->baseline !== null
                ? $this->formatRemovedRatioCell($diff->baseline->percentage, $diff->baseline->covered, $diff->baseline->statements, $row->isRemovedEverywhere())
                : '—';
        }

        $curr = $diff->current;

        if ($diff->type === ItemChangeType::Added) {
            return $this->formatAddedCoverageCell($diff, $curr, $row->isAddedEverywhere(), $newFileCoverageThreshold);
        }

        if ($diff->percentageDelta !== 0.0) {
            return sprintf('%.2f%% %s (%d/%d)', $curr->percentage, $this->primitives->formatFloatDeltaBadge($diff->percentageDelta), $curr->covered, $curr->statements);
        }

        $ratioPart = $this->primitives->formatModifiedRatio(
            $diff->baseline?->covered,
            $diff->baseline?->statements,
            $curr->covered,
            $curr->statements,
            true,
        );

        return sprintf('%.2f%% (%s)', $curr->percentage, $ratioPart);
    }

    public function formatCrapCell(UnifiedItemRow $row): string
    {
        $diff = $row->coverageDiff;
        if ($diff?->type === ItemChangeType::Removed && $diff->baseline?->maxCrap !== null) {
            return $row->isRemovedEverywhere()
                ? sprintf('~~%.2f~~', $diff->baseline->maxCrap)
                : sprintf('~~%.2f~~ %s', $diff->baseline->maxCrap, ReportIcon::Removed->value);
        }

        $maxCrap = $row->currentCoverage?->maxCrap;
        if ($maxCrap === null) {
            return '—';
        }

        if ($diff?->type === ItemChangeType::Added) {
            $hotspots = $this->primitives->formatCrapHotspotsSuffix($row->currentCoverage->crapHotspots);

            return $row->isAddedEverywhere()
                ? sprintf('%.2f%s', $maxCrap, $hotspots)
                : sprintf('%.2f%s %s', $maxCrap, $hotspots, ReportIcon::Added->value);
        }

        if ($diff?->type === ItemChangeType::Modified && $diff->maxCrapDelta !== null && $diff->maxCrapDelta !== 0.0) {
            return sprintf('%.2f %s', $maxCrap, $this->primitives->formatFloatDeltaBadge($diff->maxCrapDelta, suffix: '', lowerIsBetter: true));
        }

        return sprintf('%.2f', $maxCrap);
    }

    public function formatComplexityCell(UnifiedItemRow $row): string
    {
        $diff = $row->complexityDiff;
        if ($diff === null) {
            return $row->currentComplexity !== null
                ? $this->formatComplexitySnapshot($row->currentComplexity)
                : '—';
        }

        if ($diff->type === ItemChangeType::Removed || $diff->current === null) {
            return $diff->baseline !== null
                ? sprintf($row->isRemovedEverywhere() ? '~~%s~~' : '~~%s~~ ' . ReportIcon::Removed->value, $this->formatComplexitySnapshot($diff->baseline))
                : '—';
        }

        $curr = $diff->current;

        if ($diff->type === ItemChangeType::Added) {
            $snapshot = $this->formatComplexitySnapshot($curr);

            return $row->isAddedEverywhere() ? $snapshot : sprintf('%s %s', $snapshot, ReportIcon::Added->value);
        }

        return $this->formatModifiedComplexityCell($row, $diff, $curr);
    }

    public function formatTypesCell(UnifiedItemRow $row): string
    {
        $diff = $row->typesDiff;
        if ($diff === null) {
            return $row->currentTypes !== null
                ? sprintf('%.2f%% (%d/%d%s)', $row->currentTypes->percentage, $row->currentTypes->typed, $row->currentTypes->total, $this->primitives->formatInlineMixed($row->currentTypes->mixed))
                : '—';
        }

        if ($diff->type === ItemChangeType::Removed || $diff->current === null) {
            return $this->formatRemovedTypesCell($row, $diff);
        }

        $curr = $diff->current;
        $mixed = $this->primitives->formatInlineMixed($curr->mixed);

        if ($diff->type === ItemChangeType::Added) {
            return $row->isAddedEverywhere()
                ? sprintf('%.2f%% (%d/%d%s)', $curr->percentage, $curr->typed, $curr->total, $mixed)
                : sprintf('%.2f%% %s (%d/%d%s)', $curr->percentage, ReportIcon::Added->value, $curr->typed, $curr->total, $mixed);
        }

        return $this->formatModifiedTypesCell($diff, $curr, $mixed);
    }

    public function formatDebtCell(UnifiedItemRow $row): string
    {
        $diff = $row->debtDiff;
        if ($diff === null) {
            return $row->currentDebt !== null ? (string) $row->currentDebt : '—';
        }

        if ($row->isRemovedEverywhere() && $diff->baseline !== null) {
            return sprintf('~~%d~~', $diff->baseline);
        }

        $curr = $diff->current ?? 0;
        if ($diff->delta === 0) {
            return (string) $curr;
        }

        return sprintf(
            '%d %s **%s**',
            $curr,
            $this->primitives->formatTrendBadge($diff->delta, lowerIsBetter: true),
            $this->primitives->formatSignedInt($diff->delta),
        );
    }

    private function formatAddedCoverageCell(
        ItemDiff $diff,
        ItemMetrics $curr,
        bool $addedEverywhere,
        float $newFileCoverageThreshold,
    ): string {
        if ($diff->isNewWithLowCoverage($newFileCoverageThreshold)) {
            $badge = $addedEverywhere
                ? ReportIcon::Warning->value . ' **Low**'
                : ReportIcon::Warning->value . ' **New (low)**';

            return sprintf('%.2f%% %s (%d/%d)', $curr->percentage, $badge, $curr->covered, $curr->statements);
        }

        return $addedEverywhere
            ? sprintf('%.2f%% (%d/%d)', $curr->percentage, $curr->covered, $curr->statements)
            : sprintf('%.2f%% %s (%d/%d)', $curr->percentage, ReportIcon::Added->value, $curr->covered, $curr->statements);
    }

    private function formatRemovedRatioCell(float $percentage, int $numerator, int $denominator, bool $removedEverywhere): string
    {
        return $removedEverywhere
            ? sprintf('~~%.2f%% (%d/%d)~~', $percentage, $numerator, $denominator)
            : sprintf('~~%.2f%%~~ %s (~~%d/%d~~)', $percentage, ReportIcon::Removed->value, $numerator, $denominator);
    }

    private function formatComplexitySnapshot(ComplexityItemMetrics $metrics): string
    {
        return sprintf(
            'cog %d (tot %d) · cyc %d (tot %d)',
            $metrics->cognitive->max,
            $metrics->cognitive->total,
            $metrics->cyclomatic->max,
            $metrics->cyclomatic->total,
        );
    }

    private function formatModifiedComplexityCell(UnifiedItemRow $row, ComplexityItemDiff $diff, ComplexityItemMetrics $curr): string
    {
        if (
            $diff->cognitiveMaxDelta === 0
            && $diff->cyclomaticMaxDelta === 0
            && $diff->cognitiveTotalDelta === 0
            && $diff->cyclomaticTotalDelta === 0
        ) {
            return $this->formatComplexitySnapshot($curr);
        }

        $badge = match (true) {
            $row->isComplexityWorse() => ReportIcon::Regressed->value,
            $row->isComplexityBetter() => ReportIcon::Improved->value,
            default => null,
        };
        $cogPart = $this->formatComplexityMetricPart('cog', $curr->cognitive->max, $curr->cognitive->total, $diff->cognitiveMaxDelta, $diff->cognitiveTotalDelta);
        $cycPart = $this->formatComplexityMetricPart('cyc', $curr->cyclomatic->max, $curr->cyclomatic->total, $diff->cyclomaticMaxDelta, $diff->cyclomaticTotalDelta);

        return $badge !== null
            ? sprintf('%s %s · %s', $badge, $cogPart, $cycPart)
            : sprintf('%s · %s', $cogPart, $cycPart);
    }

    private function formatComplexityMetricPart(string $label, int $max, int $total, int $maxDelta, int $totalDelta): string
    {
        if ($maxDelta !== 0) {
            $totalPart = $totalDelta !== 0
                ? sprintf('tot %d, **%s**', $total, $this->primitives->formatSignedInt($totalDelta))
                : sprintf('tot %d', $total);

            return sprintf('%s %d (**%s**, %s)', $label, $max, $this->primitives->formatSignedInt($maxDelta), $totalPart);
        }

        if ($totalDelta !== 0) {
            return sprintf('%s %d (tot %d, **%s**)', $label, $max, $total, $this->primitives->formatSignedInt($totalDelta));
        }

        return sprintf('%s %d (tot %d)', $label, $max, $total);
    }

    private function formatRemovedTypesCell(UnifiedItemRow $row, TypeCoverageItemDiff $diff): string
    {
        if ($diff->baseline === null) {
            return '—';
        }

        $base = $diff->baseline;
        $mixed = $this->primitives->formatInlineMixed($base->mixed);

        return $row->isRemovedEverywhere()
            ? sprintf('~~%.2f%% (%d/%d%s)~~', $base->percentage, $base->typed, $base->total, $mixed)
            : sprintf('~~%.2f%%~~ %s (~~%d/%d%s~~)', $base->percentage, ReportIcon::Removed->value, $base->typed, $base->total, $mixed);
    }

    private function formatModifiedTypesCell(TypeCoverageItemDiff $diff, TypeBucket $curr, string $mixed): string
    {
        $ratioPart = $this->primitives->formatModifiedRatio(
            $diff->baseline?->typed,
            $diff->baseline?->total,
            $curr->typed,
            $curr->total,
            $diff->percentageDelta === 0.0,
        );

        $hasMixedDelta = $diff->mixedDelta !== null && $diff->mixedDelta !== 0;
        $mixedDetail = $hasMixedDelta
            ? sprintf(', %d→%d mixed', $diff->baseline->mixed ?? 0, $curr->mixed ?? 0)
            : $mixed;

        if ($diff->percentageDelta !== 0.0) {
            $mixedDeltaPart = $hasMixedDelta
                ? sprintf(' · **mixed %s**', $this->primitives->formatSignedInt($diff->mixedDelta))
                : '';

            return sprintf('%.2f%% %s%s (%s%s)', $curr->percentage, $this->primitives->formatFloatDeltaBadge($diff->percentageDelta), $mixedDeltaPart, $ratioPart, $mixedDetail);
        }

        if ($hasMixedDelta) {
            $badge = $this->primitives->formatTrendBadge($diff->mixedDelta, lowerIsBetter: true);

            return sprintf(
                '%.2f%% %s **mixed %s** (%s%s)',
                $curr->percentage,
                $badge,
                $this->primitives->formatSignedInt($diff->mixedDelta),
                $ratioPart,
                $mixedDetail,
            );
        }

        return sprintf('%.2f%% (%s%s)', $curr->percentage, $ratioPart, $mixedDetail);
    }
}
