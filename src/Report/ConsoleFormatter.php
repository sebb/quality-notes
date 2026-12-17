<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Report;

use Sebb\QualityNotes\Diff\ComplexityDiff;
use Sebb\QualityNotes\Diff\ComplexityItemDiff;
use Sebb\QualityNotes\Diff\CoverageDiff;
use Sebb\QualityNotes\Diff\DebtDiff;
use Sebb\QualityNotes\Diff\DebtItemDiff;
use Sebb\QualityNotes\Diff\ItemChangeType;
use Sebb\QualityNotes\Diff\ItemDiff;
use Sebb\QualityNotes\Diff\QualityDiff;
use Sebb\QualityNotes\Diff\TypeCoverageDiff;
use Sebb\QualityNotes\Diff\TypeCoverageItemDiff;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Output\OutputInterface;

final readonly class ConsoleFormatter
{
    public function __construct(
        private ConsoleStyleHelper $style,
        private ReportItemSorter $sorter,
    ) {
    }

    public function render(QualityDiff $diff, OutputInterface $output, float $newFileCoverageThreshold = 0.0): void
    {
        $hasPreviousSection = false;

        if ($diff->coverage !== null) {
            $this->separateSection($hasPreviousSection, $output);
            $this->renderCoverage($diff->coverage, $output, $newFileCoverageThreshold);
        }

        if ($diff->complexity !== null) {
            $this->separateSection($hasPreviousSection, $output);
            $this->renderComplexity($diff->complexity, $output);
        }

        if ($diff->types !== null) {
            $this->separateSection($hasPreviousSection, $output);
            $this->renderTypes($diff->types, $output);
        }

        if ($diff->debt !== null) {
            $this->separateSection($hasPreviousSection, $output);
            $this->renderDebt($diff->debt, $output);
        }
    }

    private function separateSection(bool &$hasPreviousSection, OutputInterface $output): void
    {
        if ($hasPreviousSection) {
            $output->writeln('');
        }

        $hasPreviousSection = true;
    }

    private function renderCoverage(CoverageDiff $diff, OutputInterface $output, float $newFileCoverageThreshold = 0.0): void
    {
        $project = $diff->current->project;
        $hasBaseline = $this->renderPercentageHeader(
            $output,
            label: 'Test Coverage',
            unit: 'statements',
            currentPercentage: $project->percentage,
            baselinePercentage: $diff->baseline?->project->percentage,
            percentageDelta: $diff->projectPercentageDelta,
            currentCount: $project->covered,
            currentTotal: $project->statements,
            suffix: $this->formatCoverageCrapSuffix($project->maxCrap, $project->crapHotspots),
            baselineCommit: $diff->baselineCommit,
            commitsBehindTarget: $diff->commitsBehindTarget,
        );

        if (!$hasBaseline) {
            return;
        }

        if ($diff->changedItems === []) {
            $output->writeln('No item-level coverage changes.');

            return;
        }

        $rows = array_map(
            fn (ItemDiff $itemDiff): array => $this->buildCoverageRow($itemDiff, $newFileCoverageThreshold),
            $this->sorter->sortCoverageItems($diff->changedItems, $newFileCoverageThreshold),
        );
        $this->renderPercentageTable($output, 'Statements', $rows);
    }

    private function renderTypes(TypeCoverageDiff $diff, OutputInterface $output): void
    {
        $project = $diff->current->project;
        $hasBaseline = $this->renderPercentageHeader(
            $output,
            label: 'Type Coverage',
            unit: 'declarations',
            currentPercentage: $project->percentage,
            baselinePercentage: $diff->baseline?->project->percentage,
            percentageDelta: $diff->projectPercentageDelta,
            currentCount: $project->typed,
            currentTotal: $project->total,
            suffix: $this->formatMixedSuffix($project->mixed, $diff->projectMixedDelta),
            baselineCommit: $diff->baselineCommit,
            commitsBehindTarget: $diff->commitsBehindTarget,
        );

        if (!$hasBaseline) {
            return;
        }

        if ($diff->changedItems === []) {
            $output->writeln('No item-level type coverage changes.');

            return;
        }

        $rows = array_map(
            $this->buildTypeRow(...),
            $this->sorter->sortTypeItems($diff->changedItems),
        );
        $this->renderPercentageTable($output, 'Declarations', $rows);
    }

    private function renderPercentageHeader(
        OutputInterface $output,
        string $label,
        string $unit,
        float $currentPercentage,
        ?float $baselinePercentage,
        ?float $percentageDelta,
        int $currentCount,
        int $currentTotal,
        string $suffix,
        ?string $baselineCommit,
        int $commitsBehindTarget,
    ): bool {
        if ($baselinePercentage === null) {
            $output->writeln(sprintf(
                '<info>%s:</info> <options=bold>%.2f%%</> (%d/%d %s%s) — <comment>no baseline note found</comment>',
                $label,
                $currentPercentage,
                $currentCount,
                $currentTotal,
                $unit,
                $suffix,
            ));

            return false;
        }

        $delta = $percentageDelta ?? 0.0;
        $baselineRef = $this->style->formatBaselineReference($baselineCommit, $commitsBehindTarget);
        if ($delta === 0.0) {
            $output->writeln(sprintf(
                '<info>%s:</info> <options=bold>%.2f%%</> (<fg=gray>unchanged</> vs %s | %d/%d %s%s)',
                $label,
                $currentPercentage,
                $baselineRef,
                $currentCount,
                $currentTotal,
                $unit,
                $suffix,
            ));

            return true;
        }

        $output->writeln(sprintf(
            '<info>%s:</info> %.2f%% ➔ <options=bold>%.2f%%</> (%s vs %s | %d/%d %s%s)',
            $label,
            $baselinePercentage,
            $currentPercentage,
            $this->style->formatColoredPercentDelta($delta),
            $baselineRef,
            $currentCount,
            $currentTotal,
            $unit,
            $suffix,
        ));

        return true;
    }

    /**
     * @param list<list<string>> $rows
     */
    private function renderPercentageTable(OutputInterface $output, string $countHeader, array $rows): void
    {
        $output->writeln('');
        $table = new Table($output);
        $table->setHeaders(['Status', 'Class / File', 'Baseline', 'Current', 'Delta', $countHeader]);
        $table->setRows($rows);
        $table->render();
    }

    /**
     * @return list<string>
     */
    private function buildCoverageRow(ItemDiff $itemDiff, float $newFileCoverageThreshold): array
    {
        $isLowCoverageNew = $itemDiff->isNewWithLowCoverage($newFileCoverageThreshold);
        $stmtsStr = $this->style->formatCountRatio(
            $itemDiff->type,
            $itemDiff->percentageDelta,
            $itemDiff->baseline?->covered,
            $itemDiff->baseline?->statements,
            $itemDiff->current?->covered,
            $itemDiff->current?->statements,
        );

        return [
            $this->style->formatChangeStatus($itemDiff->type, $itemDiff->percentageDelta <=> 0.0, $isLowCoverageNew),
            $this->style->escape($itemDiff->name),
            $itemDiff->baseline !== null ? sprintf('%.2f%%', $itemDiff->baseline->percentage) : 'N/A',
            $itemDiff->current !== null ? sprintf('%.2f%%', $itemDiff->current->percentage) : 'N/A',
            $this->style->formatItemPercentDelta($itemDiff->type, $itemDiff->percentageDelta, $isLowCoverageNew),
            $stmtsStr,
        ];
    }

    /**
     * @return list<string>
     */
    private function buildTypeRow(TypeCoverageItemDiff $itemDiff): array
    {
        $declStr = $this->style->formatCountRatio(
            $itemDiff->type,
            $itemDiff->percentageDelta,
            $itemDiff->baseline?->typed,
            $itemDiff->baseline?->total,
            $itemDiff->current?->typed,
            $itemDiff->current?->total,
        ) . $this->formatItemMixedSuffix($itemDiff);

        return [
            $this->style->formatChangeStatus($itemDiff->type, $this->resolveTypesDirection($itemDiff)),
            $this->style->escape($itemDiff->name),
            $itemDiff->baseline !== null ? sprintf('%.2f%%', $itemDiff->baseline->percentage) : 'N/A',
            $itemDiff->current !== null ? sprintf('%.2f%%', $itemDiff->current->percentage) : 'N/A',
            $this->formatTypeItemDelta($itemDiff),
            $declStr,
        ];
    }

    private function renderComplexity(ComplexityDiff $diff, OutputInterface $output): void
    {
        $project = $diff->current->project;

        if ($diff->baseline === null) {
            $output->writeln(sprintf(
                '<info>Complexity:</info> Cognitive max <options=bold>%d</> (avg %.2f, %d hotspots), Cyclomatic max <options=bold>%d</> (avg %.2f) — <comment>no baseline note found</comment>',
                $project->cognitive->max,
                $project->cognitive->avg,
                $project->cognitive->hotspots ?? 0,
                $project->cyclomatic->max,
                $project->cyclomatic->avg,
            ));

            return;
        }

        $this->renderCognitiveSummary($diff, $output);
        $this->renderCyclomaticSummary($diff, $output);

        if ($diff->changedItems === []) {
            $output->writeln('No item-level complexity changes.');

            return;
        }

        $this->renderComplexityTable($diff->changedItems, $output);
    }

    private function renderCognitiveSummary(ComplexityDiff $diff, OutputInterface $output): void
    {
        $project = $diff->current->project;
        $maxDelta = $diff->cognitiveMaxDelta ?? 0;
        $avgDelta = $diff->cognitiveAvgDelta ?? 0.0;
        $hotspotsDelta = $diff->cognitiveHotspotsDelta ?? 0;
        $baselineRef = $this->style->formatBaselineReference($diff->baselineCommit, $diff->commitsBehindTarget);

        if ($maxDelta !== 0) {
            $output->writeln(sprintf(
                '<info>Cognitive Complexity:</info> max %d ➔ <options=bold>%d</> (%s vs %s | avg %.2f, %d hotspots)',
                $diff->baseline?->project->cognitive->max ?? 0,
                $project->cognitive->max,
                $this->style->formatColoredIntDelta($maxDelta, lowerIsBetter: true),
                $baselineRef,
                $project->cognitive->avg,
                $project->cognitive->hotspots ?? 0,
            ));

            return;
        }

        $deltaText = ($avgDelta === 0.0 && $hotspotsDelta === 0)
            ? '<fg=gray>unchanged</>'
            : $this->style->formatFlatMaxComplexityDelta($avgDelta, $hotspotsDelta);

        $output->writeln(sprintf(
            '<info>Cognitive Complexity:</info> max <options=bold>%d</> (%s vs %s | avg %.2f, %d hotspots)',
            $project->cognitive->max,
            $deltaText,
            $baselineRef,
            $project->cognitive->avg,
            $project->cognitive->hotspots ?? 0,
        ));
    }

    private function renderCyclomaticSummary(ComplexityDiff $diff, OutputInterface $output): void
    {
        $project = $diff->current->project;
        $maxDelta = $diff->cyclomaticMaxDelta ?? 0;
        $avgDelta = $diff->cyclomaticAvgDelta ?? 0.0;

        if ($maxDelta !== 0) {
            $output->writeln(sprintf(
                '<info>Cyclomatic Complexity:</info> max %d ➔ <options=bold>%d</> (%s | avg %.2f, %d methods)',
                $diff->baseline?->project->cyclomatic->max ?? 0,
                $project->cyclomatic->max,
                $this->style->formatColoredIntDelta($maxDelta, lowerIsBetter: true),
                $project->cyclomatic->avg,
                $project->methods,
            ));

            return;
        }

        $deltaText = $avgDelta === 0.0
            ? '<fg=gray>unchanged</>'
            : $this->style->formatFlatMaxComplexityDelta($avgDelta);

        $output->writeln(sprintf(
            '<info>Cyclomatic Complexity:</info> max <options=bold>%d</> (%s | avg %.2f, %d methods)',
            $project->cyclomatic->max,
            $deltaText,
            $project->cyclomatic->avg,
            $project->methods,
        ));
    }

    /**
     * @param array<string, ComplexityItemDiff> $changedItems
     */
    private function renderComplexityTable(array $changedItems, OutputInterface $output): void
    {
        $output->writeln('');
        $table = new Table($output);
        $table->setHeaders(['Status', 'Class / File', 'Cognitive (Max/Tot)', 'Cyclomatic (Max/Tot)', 'Delta']);

        foreach ($this->sorter->sortComplexityItems($changedItems) as $itemDiff) {
            $table->addRow($this->buildComplexityRow($itemDiff));
        }

        $table->render();
    }

    /**
     * @return list<string>
     */
    private function buildComplexityRow(ComplexityItemDiff $itemDiff): array
    {
        $cogStr = $this->formatComplexityPair(
            $itemDiff->baseline?->cognitive->max,
            $itemDiff->baseline?->cognitive->total,
            $itemDiff->current?->cognitive->max,
            $itemDiff->current?->cognitive->total,
        );
        $cycStr = $this->formatComplexityPair(
            $itemDiff->baseline?->cyclomatic->max,
            $itemDiff->baseline?->cyclomatic->total,
            $itemDiff->current?->cyclomatic->max,
            $itemDiff->current?->cyclomatic->total,
        );

        $direction = $this->resolveComplexityDirection($itemDiff);

        return [
            $this->style->formatChangeStatus($itemDiff->type, $direction),
            $this->style->escape($itemDiff->name),
            $cogStr,
            $cycStr,
            $this->formatComplexityDelta($itemDiff),
        ];
    }

    private function formatComplexityPair(?int $baseMax, ?int $baseTotal, ?int $currMax, ?int $currTotal): string
    {
        if ($currMax !== null && $currTotal !== null) {
            return sprintf('%d/%d', $currMax, $currTotal);
        }

        return sprintf('was %d/%d', $baseMax ?? 0, $baseTotal ?? 0);
    }

    private function resolveComplexityDirection(ComplexityItemDiff $itemDiff): int
    {
        if ($itemDiff->cognitiveMaxDelta > 0 || $itemDiff->cyclomaticMaxDelta > 0) {
            return -1;
        }

        if ($itemDiff->cognitiveMaxDelta < 0 || $itemDiff->cyclomaticMaxDelta < 0) {
            return 1;
        }

        return 0;
    }

    private function formatComplexityDelta(ComplexityItemDiff $itemDiff): string
    {
        return match ($itemDiff->type) {
            ItemChangeType::Added => '<fg=green>new</>',
            ItemChangeType::Removed => '<fg=yellow>removed</>',
            ItemChangeType::Modified => $this->formatModifiedComplexityDelta($itemDiff),
        };
    }

    private function formatModifiedComplexityDelta(ComplexityItemDiff $itemDiff): string
    {
        if ($itemDiff->cognitiveMaxDelta !== 0 || $itemDiff->cyclomaticMaxDelta !== 0) {
            return $this->formatMaxComplexityDelta($itemDiff);
        }

        if ($itemDiff->cognitiveTotalDelta !== 0 || $itemDiff->cyclomaticTotalDelta !== 0) {
            return $this->formatTotalComplexityDelta($itemDiff);
        }

        return '<fg=gray>unchanged</>';
    }

    private function formatMaxComplexityDelta(ComplexityItemDiff $itemDiff): string
    {
        $parts = [];
        if ($itemDiff->cognitiveMaxDelta !== 0) {
            $parts[] = $this->style->formatColoredIntDelta($itemDiff->cognitiveMaxDelta, lowerIsBetter: true);
        }
        if ($itemDiff->cyclomaticMaxDelta !== 0) {
            $parts[] = 'cyc ' . $this->style->formatColoredIntDelta($itemDiff->cyclomaticMaxDelta, lowerIsBetter: true);
        }

        return implode(', ', $parts);
    }

    private function formatTotalComplexityDelta(ComplexityItemDiff $itemDiff): string
    {
        $parts = [];
        if ($itemDiff->cognitiveTotalDelta !== 0) {
            $parts[] = sprintf('tot %+d', $itemDiff->cognitiveTotalDelta);
        }
        if ($itemDiff->cyclomaticTotalDelta !== 0) {
            $parts[] = sprintf('cyc tot %+d', $itemDiff->cyclomaticTotalDelta);
        }

        return sprintf('<fg=gray>%s</>', implode(', ', $parts));
    }

    private function renderDebt(DebtDiff $diff, OutputInterface $output): void
    {
        $toolsSuffix = $this->formatDebtToolsSuffix($diff);

        if ($diff->baseline === null) {
            $output->writeln(sprintf(
                '<info>Baseline Debt:</info> <options=bold>%d</> (%s) — <comment>no baseline note found</comment>',
                $diff->current->total,
                $toolsSuffix,
            ));

            return;
        }

        $delta = $diff->projectDelta ?? 0;
        $baselineRef = $this->style->formatBaselineReference($diff->baselineCommit, $diff->commitsBehindTarget);
        if ($delta === 0) {
            $output->writeln(sprintf(
                '<info>Baseline Debt:</info> <options=bold>%d</> (<fg=gray>unchanged</> vs %s | %s)',
                $diff->current->total,
                $baselineRef,
                $toolsSuffix,
            ));
        } else {
            $output->writeln(sprintf(
                '<info>Baseline Debt:</info> %d ➔ <options=bold>%d</> (%s vs %s | %s)',
                $diff->baseline->total,
                $diff->current->total,
                $this->style->formatColoredIntDelta($delta, lowerIsBetter: true),
                $baselineRef,
                $toolsSuffix,
            ));
        }

        if ($diff->changedItems === []) {
            $output->writeln('No item-level baseline debt changes.');

            return;
        }

        $this->renderDebtTable($diff->changedItems, $output);
    }

    private function formatDebtToolsSuffix(DebtDiff $diff): string
    {
        if ($diff->current->tools === []) {
            return 'total';
        }

        $parts = [];
        foreach ($diff->current->tools as $tool => $summary) {
            $parts[] = sprintf('%s: %d', $this->style->escape($tool), $summary->total);
        }

        return implode(', ', $parts);
    }

    /**
     * @param array<string, DebtItemDiff> $changedItems
     */
    private function renderDebtTable(array $changedItems, OutputInterface $output): void
    {
        $output->writeln('');
        $table = new Table($output);
        $table->setHeaders(['Status', 'Class / File', 'Baseline', 'Current', 'Delta']);

        foreach ($this->sorter->sortDebtItems($changedItems) as $itemDiff) {
            $table->addRow($this->buildDebtRow($itemDiff));
        }

        $table->render();
    }

    /**
     * @return list<string>
     */
    private function buildDebtRow(DebtItemDiff $itemDiff): array
    {
        return [
            $this->formatDebtChangeStatus($itemDiff, 0 <=> $itemDiff->delta),
            $this->style->escape($itemDiff->name),
            (string) ($itemDiff->baseline ?? 0),
            (string) ($itemDiff->current ?? 0),
            $this->style->formatColoredIntDelta($itemDiff->delta, lowerIsBetter: true),
        ];
    }

    private function formatDebtChangeStatus(DebtItemDiff $itemDiff, int $direction): string
    {
        return match ($itemDiff->type) {
            ItemChangeType::Added => '<fg=red>NEW DEBT</>',
            ItemChangeType::Removed => '<fg=green>CLEARED</>',
            ItemChangeType::Modified => $this->style->formatChangeStatus($itemDiff->type, $direction),
        };
    }

    private function formatMixedSuffix(?int $mixed, ?int $mixedDelta = null): string
    {
        $mixedCount = $mixed ?? 0;
        if ($mixedCount === 0 && ($mixedDelta ?? 0) === 0) {
            return '';
        }

        if ($mixedDelta !== null && $mixedDelta !== 0) {
            return sprintf(' | %d mixed (%s)', $mixedCount, $this->style->formatColoredIntDelta($mixedDelta, lowerIsBetter: true));
        }

        return sprintf(' | %d mixed', $mixedCount);
    }

    private function resolveTypesDirection(TypeCoverageItemDiff $itemDiff): int
    {
        if ($itemDiff->percentageDelta !== 0.0) {
            return $itemDiff->percentageDelta <=> 0.0;
        }

        if ($itemDiff->mixedDelta !== null && $itemDiff->mixedDelta !== 0) {
            return $itemDiff->mixedDelta < 0 ? 1 : -1;
        }

        return 0;
    }

    private function formatTypeItemDelta(TypeCoverageItemDiff $itemDiff): string
    {
        if (
            $itemDiff->type === ItemChangeType::Modified
            && $itemDiff->percentageDelta === 0.0
            && $itemDiff->mixedDelta !== null
            && $itemDiff->mixedDelta !== 0
        ) {
            return 'mixed ' . $this->style->formatColoredIntDelta($itemDiff->mixedDelta, lowerIsBetter: true);
        }

        return $this->style->formatItemPercentDelta($itemDiff->type, $itemDiff->percentageDelta);
    }

    private function formatItemMixedSuffix(TypeCoverageItemDiff $itemDiff): string
    {
        if ($itemDiff->type === ItemChangeType::Modified && $itemDiff->mixedDelta !== null && $itemDiff->mixedDelta !== 0) {
            return sprintf(' (%d→%d mixed)', $itemDiff->baseline->mixed ?? 0, $itemDiff->current->mixed ?? 0);
        }

        $mixed = $itemDiff->type === ItemChangeType::Removed
            ? $itemDiff->baseline?->mixed
            : $itemDiff->current?->mixed;

        return ($mixed ?? 0) > 0 ? sprintf(' (%d mixed)', $mixed) : '';
    }

    private function formatCoverageCrapSuffix(?float $maxCrap, ?int $hotspots): string
    {
        if ($maxCrap === null) {
            return '';
        }

        $hotspotsSuffix = ($hotspots ?? 0) > 0 ? sprintf(' (%d hotspots)', $hotspots) : '';

        return sprintf(' | Max CRAP %.2f%s', $maxCrap, $hotspotsSuffix);
    }
}
