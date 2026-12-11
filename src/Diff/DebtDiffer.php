<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Diff;

use Sebb\QualityNotes\Debt\DebtSummary;

final readonly class DebtDiffer
{
    public function diff(
        DebtSummary $current,
        ?DebtSummary $baseline = null,
        ?string $baselineCommit = null,
        int $commitsBehindTarget = 0,
    ): DebtDiff {
        if ($baseline === null) {
            return new DebtDiff(
                current: $current,
                baseline: null,
                baselineCommit: null,
                changedItems: [],
                commitsBehindTarget: 0,
            );
        }

        $matchedTools = array_intersect_key($baseline->tools, $current->tools);
        if ($matchedTools === []) {
            return new DebtDiff(
                current: $current,
                baseline: null,
                baselineCommit: null,
                changedItems: [],
                commitsBehindTarget: 0,
            );
        }

        $effectiveBaseline = new DebtSummary(tools: $matchedTools);
        $changedItems = $this->diffItems(
            $effectiveBaseline->combinedItems(),
            $current->combinedItems(),
        );

        return new DebtDiff(
            current: $current,
            baseline: $effectiveBaseline,
            baselineCommit: $baselineCommit,
            changedItems: $changedItems,
            commitsBehindTarget: $commitsBehindTarget,
        );
    }

    /**
     * @param array<string, int> $baseItems
     * @param array<string, int> $currItems
     *
     * @return array<string, DebtItemDiff>
     */
    private function diffItems(array $baseItems, array $currItems): array
    {
        $allKeys = array_unique(array_merge(array_keys($baseItems), array_keys($currItems)));
        sort($allKeys);

        $changedItems = [];
        foreach ($allKeys as $key) {
            $itemDiff = $this->diffSingleItem($key, $baseItems[$key] ?? null, $currItems[$key] ?? null);
            if ($itemDiff !== null) {
                $changedItems[$key] = $itemDiff;
            }
        }

        return $changedItems;
    }

    private function diffSingleItem(string $key, ?int $baseCount, ?int $currCount): ?DebtItemDiff
    {
        if ($baseCount === null && $currCount !== null) {
            return new DebtItemDiff(name: $key, type: ItemChangeType::Added, baseline: null, current: $currCount);
        }

        if ($baseCount !== null && $currCount === null) {
            return new DebtItemDiff(name: $key, type: ItemChangeType::Removed, baseline: $baseCount, current: null);
        }

        if ($currCount !== $baseCount) {
            return new DebtItemDiff(name: $key, type: ItemChangeType::Modified, baseline: $baseCount, current: $currCount);
        }

        return null;
    }
}
