<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Diff;

use Closure;

final readonly class ItemMapDiffer
{
    /**
     * @template TItem
     * @template TDiff
     *
     * @param array<string, TItem>                                   $baselineItems
     * @param array<string, TItem>                                   $currentItems
     * @param Closure(TItem, TItem): bool                            $isModified
     * @param Closure(string, ItemChangeType, ?TItem, ?TItem): TDiff $createDiff
     *
     * @return array<string, TDiff>
     */
    public function diff(
        array $baselineItems,
        array $currentItems,
        Closure $isModified,
        Closure $createDiff,
    ): array {
        $allKeys = array_unique(array_merge(
            array_keys($baselineItems),
            array_keys($currentItems),
        ));
        sort($allKeys);

        $changedItems = [];

        foreach ($allKeys as $key) {
            $hasBase = array_key_exists($key, $baselineItems);
            $hasCurr = array_key_exists($key, $currentItems);

            if (!$hasBase) {
                if ($hasCurr) {
                    $changedItems[$key] = $createDiff($key, ItemChangeType::Added, null, $currentItems[$key]);
                }
                continue;
            }

            if (!$hasCurr) {
                $changedItems[$key] = $createDiff($key, ItemChangeType::Removed, $baselineItems[$key], null);
                continue;
            }

            $baseItem = $baselineItems[$key];
            $currItem = $currentItems[$key];

            if ($isModified($baseItem, $currItem)) {
                $changedItems[$key] = $createDiff($key, ItemChangeType::Modified, $baseItem, $currItem);
            }
        }

        return $changedItems;
    }
}
