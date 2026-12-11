<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Report;

use Sebb\QualityNotes\Diff\DebtItemDiff;
use Sebb\QualityNotes\Diff\ItemChangeType;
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
        $names = $this->mergeDebtRowNames(
            $this->collectBaseChangedNames($diff),
            $diff->debt->changedItems ?? [],
            $pathToItemKeys,
        );

        if ($names === []) {
            return [];
        }

        $currentDebtItems = $diff->debt?->current->combinedItems() ?? [];
        $baselineDebtItems = $diff->debt?->baseline?->combinedItems() ?? [];
        $changedDebtItems = $diff->debt->changedItems ?? [];

        $rows = [];
        foreach ($names as $name) {
            $debtKeys = $this->resolveDebtKeysForRow($name, $diff->metadata, $pathToItemKeys, $changedDebtItems, $currentDebtItems);
            [$debtDiff, $currentDebt] = $this->resolveRowDebt($name, $debtKeys, $changedDebtItems, $currentDebtItems, $baselineDebtItems);
            $rows[] = $this->buildRow($name, $diff, $debtDiff, $currentDebt);
        }

        usort(
            $rows,
            static fn (UnifiedItemRow $a, UnifiedItemRow $b): int => $a->sortKey($newFileCoverageThreshold)
                <=> $b->sortKey($newFileCoverageThreshold),
        );

        return $rows;
    }

    /**
     * @return list<string>
     */
    private function collectBaseChangedNames(QualityDiff $diff): array
    {
        return array_values(array_unique(array_merge(
            array_keys($diff->coverage->changedItems ?? []),
            array_keys($diff->complexity->changedItems ?? []),
            array_keys($diff->types->changedItems ?? []),
        )));
    }

    private function buildRow(
        string $name,
        QualityDiff $diff,
        ?DebtItemDiff $debtDiff,
        ?int $currentDebt,
    ): UnifiedItemRow {
        return new UnifiedItemRow(
            name: $name,
            coverageDiff: $diff->coverage->changedItems[$name] ?? null,
            currentCoverage: $diff->coverage->current->items[$name] ?? null,
            complexityDiff: $diff->complexity->changedItems[$name] ?? null,
            currentComplexity: $diff->complexity->current->items[$name] ?? null,
            typesDiff: $diff->types->changedItems[$name] ?? null,
            currentTypes: $diff->types->current->items[$name] ?? null,
            debtDiff: $debtDiff,
            currentDebt: $currentDebt,
        );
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
     *
     * @return list<string>
     */
    private function resolveDebtKeysForRow(
        string $rowName,
        SourceMetadata $metadata,
        array $pathToItemKeys,
        array $changedDebtItems,
        array $currentDebtItems,
    ): array {
        $keys = [];
        if (isset($changedDebtItems[$rowName]) || isset($currentDebtItems[$rowName])) {
            $keys[] = $rowName;
        }

        $normalizedPath = $this->resolveSingleClassPath($rowName, $metadata, $pathToItemKeys);
        if (
            $normalizedPath !== null
            && $normalizedPath !== $rowName
            && (isset($changedDebtItems[$normalizedPath]) || isset($currentDebtItems[$normalizedPath]))
        ) {
            $keys[] = $normalizedPath;
        }

        return $keys;
    }

    /**
     * @param list<string>                $debtKeys
     * @param array<string, DebtItemDiff> $changedDebtItems
     * @param array<string, int>          $currentDebtItems
     * @param array<string, int>          $baselineDebtItems
     *
     * @return array{?DebtItemDiff, ?int}
     */
    private function resolveRowDebt(
        string $rowName,
        array $debtKeys,
        array $changedDebtItems,
        array $currentDebtItems,
        array $baselineDebtItems,
    ): array {
        if ($debtKeys === []) {
            return [null, null];
        }

        if (count($debtKeys) === 1) {
            $key = $debtKeys[0];

            return [$changedDebtItems[$key] ?? null, $currentDebtItems[$key] ?? null];
        }

        $currentTotal = $this->sumKeyValues($debtKeys, $currentDebtItems);
        $baselineTotal = $this->sumKeyValues($debtKeys, $baselineDebtItems);
        if ($baselineTotal === $currentTotal) {
            return [null, $currentTotal];
        }

        $type = match (true) {
            $baselineTotal === null => ItemChangeType::Added,
            $currentTotal === null => ItemChangeType::Removed,
            default => ItemChangeType::Modified,
        };

        return [
            new DebtItemDiff($rowName, $type, $baselineTotal, $currentTotal),
            $currentTotal,
        ];
    }

    /**
     * @param list<string>       $keys
     * @param array<string, int> $values
     */
    private function sumKeyValues(array $keys, array $values): ?int
    {
        $total = null;
        foreach ($keys as $key) {
            if (isset($values[$key])) {
                $total = ($total ?? 0) + $values[$key];
            }
        }

        return $total;
    }

    /**
     * @param array<string, list<string>> $pathToItemKeys
     */
    private function resolveSingleClassPath(string $rowName, SourceMetadata $metadata, array $pathToItemKeys): ?string
    {
        $location = $metadata->itemLocations[$rowName] ?? null;
        if ($location === null) {
            return null;
        }

        $normalizedPath = PathHelper::normalizePath($location->path);

        return count($pathToItemKeys[$normalizedPath] ?? []) === 1 ? $normalizedPath : null;
    }
}
