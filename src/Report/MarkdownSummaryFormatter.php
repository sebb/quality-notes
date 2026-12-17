<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Report;

use Sebb\QualityNotes\Diff\ComplexityDiff;
use Sebb\QualityNotes\Diff\CoverageDiff;
use Sebb\QualityNotes\Diff\DebtDiff;
use Sebb\QualityNotes\Diff\QualityDiff;
use Sebb\QualityNotes\Diff\TypeCoverageDiff;

final readonly class MarkdownSummaryFormatter
{
    public function __construct(
        private MarkdownPrimitives $primitives,
    ) {
    }

    /**
     * @return list<string>
     */
    public function formatLines(QualityDiff $diff): array
    {
        $lines = [
            sprintf('### %s Quality Summary', ReportIcon::Summary->value),
            '',
            $this->formatBaselineHeaderLine($diff),
            '',
            '| Metric | Baseline | Current | Change |',
            '| :--- | ---: | ---: | :--- |',
        ];

        return $this->appendSummaryRows($lines, $diff);
    }

    /**
     * @param list<string> $lines
     *
     * @return list<string>
     */
    private function appendSummaryRows(array $lines, QualityDiff $diff): array
    {
        if ($diff->coverage !== null) {
            $lines[] = $this->formatCoverageSummaryRow($diff->coverage);

            if ($diff->coverage->current->project->maxCrap !== null) {
                $lines[] = $this->formatCrapSummaryRow($diff->coverage);
            }
        }

        if ($diff->complexity !== null) {
            $lines[] = $this->formatCognitiveSummaryRow($diff->complexity);
            $lines[] = $this->formatCyclomaticSummaryRow($diff->complexity);
        }

        if ($diff->types !== null) {
            $lines[] = $this->formatTypeSummaryRow($diff->types);
        }

        if ($diff->debt !== null) {
            $lines[] = $this->formatDebtSummaryRow($diff->debt);
        }

        return $lines;
    }

    private function formatCoverageSummaryRow(CoverageDiff $diff): string
    {
        $curr = $diff->current->project;
        $base = $diff->baseline?->project;

        $baseStr = $base !== null ? sprintf('%.2f%%', $base->percentage) : '—';
        $currStr = sprintf('%.2f%% (%d/%d)', $curr->percentage, $curr->covered, $curr->statements);
        $changeStr = $this->primitives->formatFloatDeltaBadge($diff->projectPercentageDelta);

        return sprintf('| %s Test Coverage | %s | %s | %s |', ReportIcon::TestCoverage->value, $baseStr, $currStr, $changeStr);
    }

    private function formatCrapSummaryRow(CoverageDiff $diff): string
    {
        $curr = $diff->current->project;
        $base = $diff->baseline?->project;

        $baseStr = $base?->maxCrap !== null ? sprintf('%.2f', $base->maxCrap) : '—';
        $hotspots = $this->primitives->formatCrapHotspotsSuffix($curr->crapHotspots);
        $currStr = sprintf('%.2f%s', $curr->maxCrap ?? 0.0, $hotspots);
        $changeStr = $this->primitives->formatFloatDeltaBadge(
            $diff->projectMaxCrapDelta,
            suffix: '',
            lowerIsBetter: true,
            missingBaselineText: '—',
        );

        return sprintf('| %s Max CRAP | %s | %s | %s |', ReportIcon::Crap->value, $baseStr, $currStr, $changeStr);
    }

    private function formatCognitiveSummaryRow(ComplexityDiff $diff): string
    {
        $curr = $diff->current->project->cognitive;
        $base = $diff->baseline?->project->cognitive;

        $baseHotspots = $base !== null ? $this->primitives->formatCognitiveHotspotsSuffix($base->hotspots) : '';
        $currHotspots = $this->primitives->formatCognitiveHotspotsSuffix($curr->hotspots);

        $baseStr = $base !== null ? sprintf('max %d · avg %.2f%s', $base->max, $base->avg, $baseHotspots) : '—';
        $currStr = sprintf('max %d · avg %.2f%s', $curr->max, $curr->avg, $currHotspots);
        $changeStr = $this->formatComplexitySummaryChange(
            $diff->cognitiveMaxDelta,
            $diff->cognitiveAvgDelta,
            $diff->cognitiveHotspotsDelta ?? 0,
        );

        return sprintf('| %s Cognitive Complexity | %s | %s | %s |', ReportIcon::CognitiveComplexity->value, $baseStr, $currStr, $changeStr);
    }

    private function formatCyclomaticSummaryRow(ComplexityDiff $diff): string
    {
        $curr = $diff->current->project->cyclomatic;
        $base = $diff->baseline?->project->cyclomatic;

        $baseStr = $base !== null ? sprintf('max %d · avg %.2f', $base->max, $base->avg) : '—';
        $currStr = sprintf('max %d · avg %.2f', $curr->max, $curr->avg);
        $changeStr = $this->formatComplexitySummaryChange(
            $diff->cyclomaticMaxDelta,
            $diff->cyclomaticAvgDelta,
        );

        return sprintf('| %s Cyclomatic Complexity | %s | %s | %s |', ReportIcon::CyclomaticComplexity->value, $baseStr, $currStr, $changeStr);
    }

    private function formatTypeSummaryRow(TypeCoverageDiff $diff): string
    {
        $curr = $diff->current->project;
        $base = $diff->baseline?->project;

        $baseStr = $base !== null
            ? sprintf('%.2f%%%s', $base->percentage, ($base->mixed ?? 0) > 0 ? sprintf(' (%d mixed)', $base->mixed) : '')
            : '—';
        $currStr = sprintf('%.2f%% (%d/%d%s)', $curr->percentage, $curr->typed, $curr->total, $this->primitives->formatInlineMixed($curr->mixed));
        $changeStr = $this->formatTypeSummaryChange($diff);

        return sprintf('| %s Type Coverage | %s | %s | %s |', ReportIcon::TypeCoverage->value, $baseStr, $currStr, $changeStr);
    }

    private function formatDebtSummaryRow(DebtDiff $diff): string
    {
        $baseStr = $diff->baseline !== null ? (string) $diff->baseline->total : '—';
        $toolParts = [];
        foreach ($diff->current->tools as $tool => $summary) {
            $toolParts[] = sprintf('%s: %d', $tool, $summary->total);
        }
        $currStr = $toolParts !== []
            ? sprintf('%d (%s)', $diff->current->total, implode(', ', $toolParts))
            : (string) $diff->current->total;

        $changeStr = $this->formatDebtSummaryChange($diff->projectDelta);

        return sprintf('| %s Baseline Debt | %s | %s | %s |', ReportIcon::Debt->value, $baseStr, $currStr, $changeStr);
    }

    private function formatDebtSummaryChange(?int $delta): string
    {
        if ($delta === null) {
            return ReportIcon::Added->value . ' No baseline';
        }

        if ($delta === 0) {
            return $this->primitives->formatTrendBadge(0) . ' Unchanged';
        }

        return sprintf(
            '%s **%s**',
            $this->primitives->formatTrendBadge($delta, lowerIsBetter: true),
            $this->primitives->formatSignedInt($delta),
        );
    }

    private function formatTypeSummaryChange(TypeCoverageDiff $diff): string
    {
        if ($diff->projectPercentageDelta === null) {
            return $this->primitives->formatFloatDeltaBadge(null);
        }

        if ($diff->projectPercentageDelta !== 0.0) {
            $change = $this->primitives->formatFloatDeltaBadge($diff->projectPercentageDelta);

            return $diff->projectMixedDelta !== null && $diff->projectMixedDelta !== 0
                ? sprintf('%s · mixed **%s**', $change, $this->primitives->formatSignedInt($diff->projectMixedDelta))
                : $change;
        }

        if ($diff->projectMixedDelta !== null && $diff->projectMixedDelta !== 0) {
            return sprintf(
                '%s **mixed %s**',
                $this->primitives->formatTrendBadge($diff->projectMixedDelta, lowerIsBetter: true),
                $this->primitives->formatSignedInt($diff->projectMixedDelta),
            );
        }

        return $this->primitives->formatFloatDeltaBadge(0.0);
    }

    private function formatComplexitySummaryChange(?int $maxDelta, ?float $avgDelta, int $hotspotsDelta = 0): string
    {
        if ($maxDelta === null || $avgDelta === null) {
            return ReportIcon::Added->value . ' No baseline';
        }

        if ($maxDelta === 0 && $avgDelta === 0.0 && $hotspotsDelta === 0) {
            return $this->primitives->formatTrendBadge(0) . ' Unchanged';
        }

        $badge = $this->primitives->formatTrendBadge([$maxDelta, $hotspotsDelta, $avgDelta] <=> [0, 0, 0.0], lowerIsBetter: true);
        $parts = [];

        if ($maxDelta !== 0) {
            $parts[] = 'max ' . $this->primitives->formatSignedInt($maxDelta);
        }
        if ($avgDelta !== 0.0) {
            $parts[] = 'avg ' . $this->primitives->formatSignedFloat($avgDelta);
        }
        if ($hotspotsDelta !== 0) {
            $parts[] = 'hotspots ' . $this->primitives->formatSignedInt($hotspotsDelta);
        }

        return sprintf('%s **%s**', $badge, implode(' · ', $parts));
    }

    private function formatBaselineHeaderLine(QualityDiff $diff): string
    {
        $groups = $this->groupSectionBaselines($diff);
        if ($groups === []) {
            return '*No baseline quality note found*';
        }

        if (count($groups) === 1) {
            $onlyGroup = reset($groups);

            return 'Compared against ' . $onlyGroup['formatted'];
        }

        $parts = array_map(
            static fn (array $group): string => sprintf('%s: %s', implode(', ', $group['labels']), $group['formatted']),
            $groups,
        );

        return 'Compared against ' . implode(' · ', $parts);
    }

    /**
     * @return array<string, array{formatted: string, labels: list<string>}>
     */
    private function groupSectionBaselines(QualityDiff $diff): array
    {
        /** @var array<string, ?object{baselineCommit: ?string, commitsBehindTarget: int}> $sections */
        $sections = [
            'Test Coverage' => $diff->coverage,
            'Complexity' => $diff->complexity,
            'Types' => $diff->types,
            'Baseline Debt' => $diff->debt,
        ];

        /** @var array<string, array{formatted: string, labels: list<string>}> $groups */
        $groups = [];
        foreach ($sections as $label => $section) {
            if ($section === null || $section->baselineCommit === null) {
                continue;
            }

            $key = $section->baselineCommit . ':' . $section->commitsBehindTarget;
            if (!isset($groups[$key])) {
                $groups[$key] = [
                    'formatted' => sprintf('`%s`%s', substr($section->baselineCommit, 0, 7), $this->primitives->formatBehindSuffix($section->commitsBehindTarget)),
                    'labels' => [],
                ];
            }

            $groups[$key]['labels'][] = $label;
        }

        return $groups;
    }
}
