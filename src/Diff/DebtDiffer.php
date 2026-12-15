<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Diff;

use Sebb\QualityNotes\Debt\DebtSummary;

final readonly class DebtDiffer
{
    public function __construct(
        private ItemMapDiffer $itemMapDiffer = new ItemMapDiffer(),
    ) {
    }

    public function diff(
        DebtSummary $current,
        ?DebtSummary $baseline = null,
        ?string $baselineCommit = null,
        int $commitsBehindTarget = 0,
    ): DebtDiff {
        if ($baseline === null) {
            return new DebtDiff(current: $current);
        }

        $matchedTools = array_intersect_key($baseline->tools, $current->tools);
        if ($matchedTools === []) {
            return new DebtDiff(current: $current);
        }

        $effectiveBaseline = new DebtSummary(tools: $matchedTools);
        $changedItems = $this->itemMapDiffer->diff(
            $effectiveBaseline->combinedItems(),
            $current->combinedItems(),
            static fn (int $base, int $curr): bool => $curr !== $base,
            static fn (string $key, ItemChangeType $type, ?int $base, ?int $curr): DebtItemDiff => new DebtItemDiff($key, $type, $base, $curr),
        );

        return new DebtDiff(
            current: $current,
            baseline: $effectiveBaseline,
            baselineCommit: $baselineCommit,
            changedItems: $changedItems,
            commitsBehindTarget: $commitsBehindTarget,
        );
    }
}
