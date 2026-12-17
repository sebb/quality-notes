<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Report;

use Sebb\QualityNotes\Diff\ComplexityItemDiff;
use Sebb\QualityNotes\Diff\DebtItemDiff;
use Sebb\QualityNotes\Diff\ItemChangeType;
use Sebb\QualityNotes\Diff\ItemDiff;
use Sebb\QualityNotes\Diff\TypeCoverageItemDiff;

final readonly class ReportItemSorter
{
    /**
     * @param array<string, ItemDiff> $items
     *
     * @return list<ItemDiff>
     */
    public function sortCoverageItems(array $items, float $newFileCoverageThreshold = 0.0): array
    {
        $sorted = array_values($items);

        usort(
            $sorted,
            fn (ItemDiff $a, ItemDiff $b): int => SortTier::compareKeys(
                $this->coverageSortKey($a, $newFileCoverageThreshold),
                $this->coverageSortKey($b, $newFileCoverageThreshold),
            ),
        );

        return $sorted;
    }

    /**
     * @param array<string, ComplexityItemDiff> $items
     *
     * @return list<ComplexityItemDiff>
     */
    public function sortComplexityItems(array $items): array
    {
        $sorted = array_values($items);

        usort(
            $sorted,
            fn (ComplexityItemDiff $a, ComplexityItemDiff $b): int => SortTier::compareKeys(
                $this->complexitySortKey($a),
                $this->complexitySortKey($b),
            ),
        );

        return $sorted;
    }

    /**
     * @param array<string, TypeCoverageItemDiff> $items
     *
     * @return list<TypeCoverageItemDiff>
     */
    public function sortTypeItems(array $items): array
    {
        $sorted = array_values($items);

        usort(
            $sorted,
            fn (TypeCoverageItemDiff $a, TypeCoverageItemDiff $b): int => SortTier::compareKeys(
                $this->typeSortKey($a),
                $this->typeSortKey($b),
            ),
        );

        return $sorted;
    }

    /**
     * @param array<string, DebtItemDiff> $items
     *
     * @return list<DebtItemDiff>
     */
    public function sortDebtItems(array $items): array
    {
        $sorted = array_values($items);

        usort(
            $sorted,
            static fn (DebtItemDiff $a, DebtItemDiff $b): int => [-$a->delta, $a->name] <=> [-$b->delta, $b->name],
        );

        return $sorted;
    }

    /**
     * @return array{SortTier, list<int|float|string>}
     */
    private function coverageSortKey(ItemDiff $item, float $newFileCoverageThreshold): array
    {
        return match ($item->type) {
            ItemChangeType::Added => $item->isNewWithLowCoverage($newFileCoverageThreshold)
                ? [SortTier::NewLowCoverage, [$item->current->percentage ?? 0.0, $item->name]]
                : [SortTier::Added, [$item->name]],
            ItemChangeType::Removed => [SortTier::Removed, [$item->name]],
            ItemChangeType::Modified => match (true) {
                $item->percentageDelta < 0.0 => [SortTier::Regression, [$item->percentageDelta, $item->name]],
                $item->percentageDelta > 0.0 => [SortTier::Improvement, [-$item->percentageDelta, $item->name]],
                default => [SortTier::Neutral, [$item->name]],
            },
        };
    }

    /**
     * @return array{SortTier, list<int|float|string>}
     */
    private function complexitySortKey(ComplexityItemDiff $item): array
    {
        return match ($item->type) {
            ItemChangeType::Added => [SortTier::Added, [-($item->current?->cognitive->max ?? 0), $item->name]],
            ItemChangeType::Removed => [SortTier::Removed, [$item->name]],
            ItemChangeType::Modified => $this->modifiedComplexitySortKey($item),
        };
    }

    /**
     * @return array{SortTier, list<int|float|string>}
     */
    private function modifiedComplexitySortKey(ComplexityItemDiff $item): array
    {
        if ($item->cognitiveMaxDelta > 0 || $item->cyclomaticMaxDelta > 0) {
            return [SortTier::Regression, [-max($item->cognitiveMaxDelta, $item->cyclomaticMaxDelta, 0), $item->name]];
        }

        if ($item->cognitiveMaxDelta < 0 || $item->cyclomaticMaxDelta < 0) {
            return [SortTier::Improvement, [min($item->cognitiveMaxDelta, $item->cyclomaticMaxDelta, 0), $item->name]];
        }

        return [SortTier::Neutral, [$item->name]];
    }

    /**
     * @return array{SortTier, list<int|float|string>}
     */
    private function typeSortKey(TypeCoverageItemDiff $item): array
    {
        return match ($item->type) {
            ItemChangeType::Added => [SortTier::Added, [$item->name]],
            ItemChangeType::Removed => [SortTier::Removed, [$item->name]],
            ItemChangeType::Modified => $this->modifiedTypeSortKey($item),
        };
    }

    /**
     * @return array{SortTier, list<int|float|string>}
     */
    private function modifiedTypeSortKey(TypeCoverageItemDiff $item): array
    {
        $mixedDelta = $item->mixedDelta ?? 0;

        if ($item->percentageDelta < 0.0 || $mixedDelta > 0) {
            return [SortTier::Regression, [min(0.0, $item->percentageDelta), -max(0, $mixedDelta), $item->name]];
        }

        if ($item->percentageDelta > 0.0 || $mixedDelta < 0) {
            return [SortTier::Improvement, [-max(0.0, $item->percentageDelta), min(0, $mixedDelta), $item->name]];
        }

        return [SortTier::Neutral, [$item->name]];
    }
}
