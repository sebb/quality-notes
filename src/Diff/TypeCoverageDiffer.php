<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Diff;

use Sebb\QualityNotes\Types\TypeBucket;
use Sebb\QualityNotes\Types\TypeCoverageSummary;

final readonly class TypeCoverageDiffer
{
    public function __construct(
        private ItemMapDiffer $itemMapDiffer = new ItemMapDiffer(),
    ) {
    }

    public function diff(
        TypeCoverageSummary $current,
        ?TypeCoverageSummary $baseline = null,
        ?string $baselineCommit = null,
        int $commitsBehindTarget = 0,
    ): TypeCoverageDiff {
        if ($baseline === null) {
            return new TypeCoverageDiff(current: $current);
        }

        $changedItems = $this->itemMapDiffer->diff(
            $baseline->items,
            $current->items,
            static fn (TypeBucket $base, TypeBucket $curr): bool => $curr->hasComparableChangesFrom($base),
            static fn (string $key, ItemChangeType $type, ?TypeBucket $base, ?TypeBucket $curr): TypeCoverageItemDiff => new TypeCoverageItemDiff($key, $type, $base, $curr),
        );

        return new TypeCoverageDiff(
            current: $current,
            baseline: $baseline,
            baselineCommit: $baselineCommit,
            changedItems: $changedItems,
            commitsBehindTarget: $commitsBehindTarget,
        );
    }
}
