<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Diff;

use Sebb\QualityNotes\Coverage\CoverageSummary;
use Sebb\QualityNotes\Coverage\ItemMetrics;

final readonly class CoverageDiffer
{
    public function __construct(
        private ItemMapDiffer $itemMapDiffer = new ItemMapDiffer(),
    ) {
    }

    public function diff(
        CoverageSummary $current,
        ?CoverageSummary $baseline = null,
        ?string $baselineCommit = null,
        int $commitsBehindTarget = 0,
    ): CoverageDiff {
        if ($baseline === null) {
            return new CoverageDiff(current: $current);
        }

        $changedItems = $this->itemMapDiffer->diff(
            $baseline->items,
            $current->items,
            static fn (ItemMetrics $base, ItemMetrics $curr): bool => !$base->equals($curr),
            static fn (string $key, ItemChangeType $type, ?ItemMetrics $base, ?ItemMetrics $curr): ItemDiff => new ItemDiff($key, $type, $base, $curr),
        );

        return new CoverageDiff(
            current: $current,
            baseline: $baseline,
            baselineCommit: $baselineCommit,
            changedItems: $changedItems,
            commitsBehindTarget: $commitsBehindTarget,
        );
    }
}
