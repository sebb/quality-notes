<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Report;

use Sebb\QualityNotes\Diff\DebtItemDiff;
use Sebb\QualityNotes\Diff\QualityDiff;
use Sebb\QualityNotes\Snapshot\SourceMetadata;
use Sebb\QualityNotes\Support\PathHelper;

final readonly class UnifiedItemTableBuilder
{
    /**
     * @return list<UnifiedItemRow>
     */
    public function build(QualityDiff $diff, float $newFileCoverageThreshold = 0.0): array
    {
        $pathToItemKeys = $this->buildPathToItemKeys($diff->metadata);
        $baseNames = array_values(array_unique(array_merge(
            array_keys($diff->coverage->changedItems ?? []),
            array_keys($diff->complexity->changedItems ?? []),
            array_keys($diff->types->changedItems ?? []),
        )));

        $names = $this->mergeDebtRowNames(
            $baseNames,
            $diff->debt->changedItems ?? [],
            $pathToItemKeys,
        );

        if ($names === []) {
            return [];
        }

        $currentDebtItems = $diff->debt?->current->combinedItems() ?? [];
        $changedDebtItems = $diff->debt->changedItems ?? [];

        $rows = [];
        foreach ($names as $name) {
            $debtKey = $this->resolveDebtKeyForRow($name, $diff->metadata, $pathToItemKeys, $changedDebtItems, $currentDebtItems);

            $rows[] = new UnifiedItemRow(
                name: $name,
                coverageDiff: $diff->coverage->changedItems[$name] ?? null,
                currentCoverage: $diff->coverage->current->items[$name] ?? null,
                complexityDiff: $diff->complexity->changedItems[$name] ?? null,
                currentComplexity: $diff->complexity->current->items[$name] ?? null,
                typesDiff: $diff->types->changedItems[$name] ?? null,
                currentTypes: $diff->types->current->items[$name] ?? null,
                debtDiff: $debtKey !== null ? ($changedDebtItems[$debtKey] ?? null) : null,
                currentDebt: $debtKey !== null ? ($currentDebtItems[$debtKey] ?? null) : null,
            );
        }

        usort(
            $rows,
            static fn (UnifiedItemRow $a, UnifiedItemRow $b): int => $a->sortKey($newFileCoverageThreshold)
                <=> $b->sortKey($newFileCoverageThreshold),
        );

        return $rows;
    }

    /**
     * @return array<string, list<string>>
     */
    private function buildPathToItemKeys(SourceMetadata $metadata): array
    {
        $map = [];

        foreach ($metadata->itemLocations as $itemKey => $location) {
            $normalizedPath = PathHelper::normalizePath($location->path);
            $map[$normalizedPath][] = $itemKey;
        }

        return $map;
    }

    /**
     * @param list<string>                $baseNames
     * @param array<string, DebtItemDiff> $changedDebtItems
     * @param array<string, list<string>> $pathToItemKeys
     *
     * @return list<string>
     */
    private function mergeDebtRowNames(array $baseNames, array $changedDebtItems, array $pathToItemKeys): array
    {
        $nameSet = array_fill_keys($baseNames, true);

        foreach (array_keys($changedDebtItems) as $debtKey) {
            if (isset($nameSet[$debtKey])) {
                continue;
            }

            $normalizedPath = PathHelper::normalizePath($debtKey);
            $mappedKeys = $pathToItemKeys[$normalizedPath] ?? [];
            if (count($mappedKeys) === 1) {
                $nameSet[$mappedKeys[0]] = true;
                continue;
            }

            $nameSet[$debtKey] = true;
        }

        return array_keys($nameSet);
    }

    /**
     * @param array<string, list<string>> $pathToItemKeys
     * @param array<string, DebtItemDiff> $changedDebtItems
     * @param array<string, int>          $currentDebtItems
     */
    private function resolveDebtKeyForRow(
        string $rowName,
        SourceMetadata $metadata,
        array $pathToItemKeys,
        array $changedDebtItems,
        array $currentDebtItems,
    ): ?string {
        if (isset($changedDebtItems[$rowName]) || isset($currentDebtItems[$rowName])) {
            return $rowName;
        }

        $location = $metadata->itemLocations[$rowName] ?? null;
        if ($location === null) {
            return null;
        }

        $normalizedPath = PathHelper::normalizePath($location->path);
        if (count($pathToItemKeys[$normalizedPath] ?? []) !== 1) {
            return null;
        }

        if (isset($changedDebtItems[$normalizedPath]) || isset($currentDebtItems[$normalizedPath])) {
            return $normalizedPath;
        }

        return null;
    }
}
