<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Report;

use Sebb\QualityNotes\Diff\QualityDiff;

final readonly class MarkdownUnifiedTableFormatter
{
    public function __construct(
        private UnifiedItemTableBuilder $unifiedTableBuilder,
        private MarkdownUnifiedCellFormatter $cellFormatter,
        private MarkdownPrimitives $primitives,
    ) {
    }

    /**
     * @param list<string> $lines
     *
     * @return list<string>
     */
    public function appendLines(array $lines, QualityDiff $diff, float $newFileCoverageThreshold = 0.0): array
    {
        $rows = $this->unifiedTableBuilder->build($diff, $newFileCoverageThreshold);
        if ($rows === []) {
            return $lines;
        }

        $includeCoverage = $diff->coverage !== null;
        $includeCrap = $includeCoverage && array_any($rows, static fn (UnifiedItemRow $row): bool => $row->hasCrap());
        $includeComplexity = $diff->complexity !== null;
        $includeTypes = $diff->types !== null;
        $includeDebt = $diff->debt !== null;

        $headers = ['Class / File'];
        if ($includeCoverage) {
            $headers[] = ReportIcon::TestCoverage->value . ' Coverage';
        }
        if ($includeCrap) {
            $headers[] = ReportIcon::Crap->value . ' CRAP';
        }
        if ($includeComplexity) {
            $headers[] = ReportIcon::CognitiveComplexity->value . ' Complexity (max)';
        }
        if ($includeTypes) {
            $headers[] = ReportIcon::TypeCoverage->value . ' Types';
        }
        if ($includeDebt) {
            $headers[] = ReportIcon::Debt->value . ' Debt';
        }

        $tableLines = [
            '| ' . implode(' | ', $headers) . ' |',
            '| ' . implode(' | ', array_fill(0, count($headers), ':---')) . ' |',
        ];

        foreach ($rows as $row) {
            $tableLines[] = $this->formatUnifiedRow(
                $row,
                $includeCoverage,
                $includeCrap,
                $includeComplexity,
                $includeTypes,
                $includeDebt,
                $newFileCoverageThreshold,
            );
        }

        return $this->primitives->appendCollapsibleSection($lines, 'Changed Classes / Files', count($rows), $tableLines);
    }

    private function formatUnifiedRow(
        UnifiedItemRow $row,
        bool $includeCoverage,
        bool $includeCrap,
        bool $includeComplexity,
        bool $includeTypes,
        bool $includeDebt,
        float $newFileCoverageThreshold,
    ): string {
        $escapedName = $this->primitives->escapeTableCell($row->name);
        $nameCell = match (true) {
            $row->isRemovedEverywhere() => sprintf('%s ~~`%s`~~', ReportIcon::Removed->value, $escapedName),
            $row->isAddedEverywhere() => sprintf('%s `%s`', ReportIcon::Added->value, $escapedName),
            default => sprintf('`%s`', $escapedName),
        };
        $cells = [$nameCell];

        if ($includeCoverage) {
            $cells[] = $this->cellFormatter->formatCoverageCell($row, $newFileCoverageThreshold);
        }
        if ($includeCrap) {
            $cells[] = $this->cellFormatter->formatCrapCell($row);
        }
        if ($includeComplexity) {
            $cells[] = $this->cellFormatter->formatComplexityCell($row);
        }
        if ($includeTypes) {
            $cells[] = $this->cellFormatter->formatTypesCell($row);
        }
        if ($includeDebt) {
            $cells[] = $this->cellFormatter->formatDebtCell($row);
        }

        return '| ' . implode(' | ', $cells) . ' |';
    }
}
