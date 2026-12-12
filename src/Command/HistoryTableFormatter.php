<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Command;

use Sebb\QualityNotes\Debt\DebtSummary;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Output\OutputInterface;

final readonly class HistoryTableFormatter
{
    public function render(HistoryTimeline $timeline, OutputInterface $output): void
    {
        $table = new Table($output);
        $table->setHeaders($this->buildHeaders($timeline));

        foreach ($timeline->rows as $timelineEntry) {
            $table->addRow($this->buildRow($timelineEntry, $timeline));
        }

        $table->render();
    }

    /**
     * @return list<string>
     */
    private function buildHeaders(HistoryTimeline $timeline): array
    {
        $headers = ['Commit', 'Date'];

        if ($timeline->hasCoverage) {
            $headers[] = 'Test Coverage';
            $headers[] = $timeline->hasComplexity || $timeline->hasTypes || $timeline->hasDebt ? 'Test Δ' : 'Delta';
            $headers[] = 'Statements';
        }
        if ($timeline->hasComplexity) {
            $headers[] = 'Cognitive (Max/Avg)';
            $headers[] = 'Cog Δ';
        }
        if ($timeline->hasTypes) {
            $headers[] = 'Types';
            $headers[] = 'Types Δ';
        }
        if ($timeline->hasDebt) {
            $headers[] = 'Debt';
            $headers[] = 'Debt Δ';
        }

        $headers[] = 'Subject';

        return $headers;
    }

    /**
     * @return list<string>
     */
    private function buildRow(HistoryTimelineEntry $timelineEntry, HistoryTimeline $timeline): array
    {
        $entry = $timelineEntry->entry;
        $row = [
            sprintf('<comment>%s</comment>', $entry->shortSha),
            $entry->committedAt,
        ];

        if ($timeline->hasCoverage) {
            array_push($row, ...$this->buildCoverageCells($timelineEntry));
        }

        if ($timeline->hasComplexity) {
            array_push($row, ...$this->buildComplexityCells($timelineEntry));
        }

        if ($timeline->hasTypes) {
            array_push($row, ...$this->buildTypesCells($timelineEntry));
        }

        if ($timeline->hasDebt) {
            array_push($row, ...$this->buildDebtCells($timelineEntry));
        }

        $row[] = $entry->subject;

        return $row;
    }

    /**
     * @return list<string>
     */
    private function buildCoverageCells(HistoryTimelineEntry $timelineEntry): array
    {
        $coverage = $timelineEntry->entry->snapshot?->coverage;
        if ($coverage === null) {
            return ['<fg=gray>N/A</>', '<fg=gray>-</>', '<fg=gray>-</>'];
        }

        $prevCoverage = $timelineEntry->previousCoverage;
        $deltaStr = $prevCoverage !== null
            ? $this->formatPercentDelta(round($coverage->project->percentage - $prevCoverage->project->percentage, 2))
            : '<fg=gray>-</>';

        return [
            sprintf('<options=bold>%.2f%%</>', $coverage->project->percentage),
            $deltaStr,
            sprintf('%d/%d', $coverage->project->covered, $coverage->project->statements),
        ];
    }

    /**
     * @return list<string>
     */
    private function buildComplexityCells(HistoryTimelineEntry $timelineEntry): array
    {
        $complexity = $timelineEntry->entry->snapshot?->complexity;
        if ($complexity === null) {
            return ['<fg=gray>N/A</>', '<fg=gray>-</>'];
        }

        $prevComplexity = $timelineEntry->previousComplexity;
        $deltaStr = $prevComplexity !== null
            ? $this->formatIntDelta($complexity->project->cognitive->max - $prevComplexity->project->cognitive->max, lowerIsBetter: true)
            : '<fg=gray>-</>';

        return [
            sprintf('<options=bold>%d</> / %.2f', $complexity->project->cognitive->max, $complexity->project->cognitive->avg),
            $deltaStr,
        ];
    }

    /**
     * @return list<string>
     */
    private function buildTypesCells(HistoryTimelineEntry $timelineEntry): array
    {
        $types = $timelineEntry->entry->snapshot?->types;
        if ($types === null) {
            return ['<fg=gray>N/A</>', '<fg=gray>-</>'];
        }

        $prevTypes = $timelineEntry->previousTypes;
        $deltaStr = $prevTypes !== null
            ? $this->formatPercentDelta(round($types->project->percentage - $prevTypes->project->percentage, 2))
            : '<fg=gray>-</>';

        $mixedSuffix = ($types->project->mixed ?? 0) > 0
            ? sprintf(' <fg=gray>(%d mixed)</>', $types->project->mixed)
            : '';

        return [
            sprintf('<options=bold>%.2f%%</>%s', $types->project->percentage, $mixedSuffix),
            $deltaStr,
        ];
    }

    /**
     * @return list<string>
     */
    private function buildDebtCells(HistoryTimelineEntry $timelineEntry): array
    {
        $debt = $timelineEntry->entry->snapshot?->debt;
        if ($debt === null) {
            return ['<fg=gray>N/A</>', '<fg=gray>-</>'];
        }

        $delta = $this->calculateDebtDelta($debt, $timelineEntry->previousDebt);
        $deltaStr = $delta !== null
            ? $this->formatIntDelta($delta, lowerIsBetter: true)
            : '<fg=gray>-</>';

        return [
            sprintf('<options=bold>%d</>', $debt->total),
            $deltaStr,
        ];
    }

    private function calculateDebtDelta(DebtSummary $current, ?DebtSummary $previous): ?int
    {
        if ($previous === null) {
            return null;
        }

        if ($current->tools === [] && $previous->tools === []) {
            return $current->total - $previous->total;
        }

        $matchedTools = array_intersect_key($previous->tools, $current->tools);
        if ($matchedTools === []) {
            return null;
        }

        return $current->total - (new DebtSummary(tools: $matchedTools))->total;
    }

    private function formatPercentDelta(float $delta): string
    {
        if ($delta > 0.0) {
            return sprintf('<fg=green>+%.2f%%</>', $delta);
        }

        if ($delta < 0.0) {
            return sprintf('<fg=red>%.2f%%</>', $delta);
        }

        return '<fg=gray>0.00%</>';
    }

    private function formatIntDelta(int $delta, bool $lowerIsBetter): string
    {
        if ($delta === 0) {
            return '<fg=gray>0</>';
        }

        $color = ($lowerIsBetter ? $delta < 0 : $delta > 0) ? 'green' : 'red';
        $sign = $delta > 0 ? '+' : '';

        return sprintf('<fg=%s>%s%d</>', $color, $sign, $delta);
    }
}
