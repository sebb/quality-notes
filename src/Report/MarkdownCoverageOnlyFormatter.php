<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Report;

use Sebb\QualityNotes\Coverage\ItemMetrics;
use Sebb\QualityNotes\Diff\CoverageDiff;
use Sebb\QualityNotes\Diff\ItemChangeType;
use Sebb\QualityNotes\Diff\ItemDiff;

final readonly class MarkdownCoverageOnlyFormatter
{
    public function __construct(
        private MarkdownPrimitives $primitives,
        private ReportItemSorter $sorter,
    ) {
    }

    public function format(CoverageDiff $diff, float $newFileCoverageThreshold = 0.0): string
    {
        $project = $diff->current->project;
        $crapSuffix = $this->formatCrapInlineSuffix(
            $project->maxCrap,
            $diff->projectMaxCrapDelta,
            $project->crapHotspots,
        );

        if ($diff->baseline === null) {
            return implode("\n", [
                sprintf('### %s Test Coverage: %.2f%%', ReportIcon::Summary->value, $project->percentage),
                '',
                sprintf(
                    '%d/%d statements%s · *No baseline coverage note found*',
                    $project->covered,
                    $project->statements,
                    $crapSuffix,
                ),
            ]) . "\n";
        }

        $shortCommit = $diff->baselineCommit !== null ? substr($diff->baselineCommit, 0, 7) : 'unknown';
        $behindSuffix = $this->primitives->formatBehindSuffix($diff->commitsBehindTarget);
        $delta = $diff->projectPercentageDelta ?? 0.0;
        $baselinePercentage = $diff->baseline->project->percentage;

        $emoji = $this->primitives->formatTrendBadge($delta <=> 0.0);
        [$deltaSuffix, $leadText] = match (true) {
            $delta > 0.0 => [sprintf(' (+%.2f%%)', $delta), sprintf('Up from %.2f%%', $baselinePercentage)],
            $delta < 0.0 => [sprintf(' (%.2f%%)', $delta), sprintf('Down from %.2f%%', $baselinePercentage)],
            default => ['', $diff->changedItems === [] ? 'No coverage changes' : 'Unchanged'],
        };

        $lines = [
            sprintf('### %s Test Coverage: %.2f%%%s', $emoji, $project->percentage, $deltaSuffix),
            '',
            sprintf(
                '%s vs `%s`%s · %d/%d statements%s',
                $leadText,
                $shortCommit,
                $behindSuffix,
                $project->covered,
                $project->statements,
                $crapSuffix,
            ),
        ];

        if ($diff->changedItems !== []) {
            $lines[] = '';
            $lines = $this->appendCoverageItemTable($lines, $diff->changedItems, $newFileCoverageThreshold);
        }

        return implode("\n", $lines) . "\n";
    }

    private function formatCrapInlineSuffix(?float $maxCrap, ?float $delta, ?int $hotspots): string
    {
        if ($maxCrap === null) {
            return '';
        }

        $crapDelta = $delta !== null && $delta !== 0.0
            ? sprintf(' (%s)', $this->primitives->formatSignedFloat($delta))
            : '';
        $hotspotsSuffix = ($hotspots ?? 0) > 0
            ? sprintf(', %d > %d', $hotspots, (int) ItemMetrics::CRAP_HOTSPOT_THRESHOLD)
            : '';

        return sprintf(' · Max CRAP %.2f%s%s', $maxCrap, $crapDelta, $hotspotsSuffix);
    }

    /**
     * @param list<string>            $lines
     * @param array<string, ItemDiff> $changedItems
     *
     * @return list<string>
     */
    private function appendCoverageItemTable(array $lines, array $changedItems, float $newFileCoverageThreshold): array
    {
        $lines[] = '| Class / File | Test Coverage | Change | Statements |';
        $lines[] = '| :--- | ---: | :--- | ---: |';

        foreach ($this->sorter->sortCoverageItems($changedItems, $newFileCoverageThreshold) as $itemDiff) {
            $lines[] = $this->formatCoverageItemRow($itemDiff, $newFileCoverageThreshold);
        }

        return $lines;
    }

    private function formatCoverageItemRow(ItemDiff $itemDiff, float $newFileCoverageThreshold): string
    {
        $escapedName = $this->primitives->escapeTableCell($itemDiff->name);

        if ($itemDiff->type === ItemChangeType::Removed) {
            return $this->formatRemovedCoverageRow($escapedName, $itemDiff->baseline);
        }

        return sprintf(
            '| `%s` | %s | %s | %s |',
            $escapedName,
            $this->formatCoveragePercentage($itemDiff->current),
            $this->formatCoverageChange($itemDiff, $newFileCoverageThreshold),
            $this->formatCoverageStatements($itemDiff),
        );
    }

    private function formatRemovedCoverageRow(string $escapedName, ?ItemMetrics $baseline): string
    {
        $coverageStr = $baseline !== null ? sprintf('~~%.2f%%~~', $baseline->percentage) : '—';
        $statementsStr = $baseline !== null ? sprintf('~~%d/%d~~', $baseline->covered, $baseline->statements) : '—';

        return sprintf(
            '| ~~`%s`~~ | %s | %s Removed | %s |',
            $escapedName,
            $coverageStr,
            ReportIcon::Removed->value,
            $statementsStr,
        );
    }

    private function formatCoveragePercentage(?ItemMetrics $current): string
    {
        return $current !== null ? sprintf('%.2f%%', $current->percentage) : '—';
    }

    private function formatCoverageChange(ItemDiff $itemDiff, float $newFileCoverageThreshold): string
    {
        if ($itemDiff->type !== ItemChangeType::Added) {
            return $this->primitives->formatFloatDeltaBadge($itemDiff->percentageDelta);
        }

        return $itemDiff->isNewWithLowCoverage($newFileCoverageThreshold)
            ? ReportIcon::Warning->value . ' **New (low coverage)**'
            : ReportIcon::Added->value . ' New';
    }

    private function formatCoverageStatements(ItemDiff $itemDiff): string
    {
        return $itemDiff->current !== null
            ? $this->primitives->formatModifiedRatio(
                $itemDiff->baseline?->covered,
                $itemDiff->baseline?->statements,
                $itemDiff->current->covered,
                $itemDiff->current->statements,
                $itemDiff->type === ItemChangeType::Modified && $itemDiff->percentageDelta === 0.0,
            )
            : '—';
    }
}
