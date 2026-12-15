<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Diff;

use Sebb\QualityNotes\Complexity\ComplexityItemMetrics;
use Sebb\QualityNotes\Complexity\ComplexitySummary;

final readonly class ComplexityDiffer
{
    public function __construct(
        private ItemMapDiffer $itemMapDiffer = new ItemMapDiffer(),
    ) {
    }

    public function diff(
        ComplexitySummary $current,
        ?ComplexitySummary $baseline = null,
        ?string $baselineCommit = null,
        int $commitsBehindTarget = 0,
    ): ComplexityDiff {
        if ($baseline === null) {
            return new ComplexityDiff(current: $current);
        }

        $changedItems = $this->itemMapDiffer->diff(
            $baseline->items,
            $current->items,
            static fn (ComplexityItemMetrics $base, ComplexityItemMetrics $curr): bool => !$base->equals($curr),
            static fn (string $key, ItemChangeType $type, ?ComplexityItemMetrics $base, ?ComplexityItemMetrics $curr): ComplexityItemDiff => new ComplexityItemDiff($key, $type, $base, $curr),
        );

        return new ComplexityDiff(
            current: $current,
            baseline: $baseline,
            baselineCommit: $baselineCommit,
            changedItems: $changedItems,
            commitsBehindTarget: $commitsBehindTarget,
        );
    }
}
