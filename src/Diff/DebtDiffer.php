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
        $baseItems = $effectiveBaseline->combinedItems();
        $currItems = $current->combinedItems();

        $allKeys = array_unique(array_merge(
            array_keys($baseItems),
            array_keys($currItems),
        ));
        sort($allKeys);

        $changedItems = [];

        foreach ($allKeys as $key) {
            $baseCount = $baseItems[$key] ?? null;
            $currCount = $currItems[$key] ?? null;

            if ($baseCount === null && $currCount !== null) {
                $changedItems[$key] = new DebtItemDiff(
                    name: $key,
                    type: ItemChangeType::Added,
                    baseline: null,
                    current: $currCount,
                );
                continue;
            }

            if ($baseCount !== null && $currCount === null) {
                $changedItems[$key] = new DebtItemDiff(
                    name: $key,
                    type: ItemChangeType::Removed,
                    baseline: $baseCount,
                    current: null,
                );
                continue;
            }

            if ($currCount !== $baseCount) {
                $changedItems[$key] = new DebtItemDiff(
                    name: $key,
                    type: ItemChangeType::Modified,
                    baseline: $baseCount,
                    current: $currCount,
                );
            }
        }

        return new DebtDiff(
            current: $current,
            baseline: $effectiveBaseline,
            baselineCommit: $baselineCommit,
            changedItems: $changedItems,
            commitsBehindTarget: $commitsBehindTarget,
        );
    }
}
