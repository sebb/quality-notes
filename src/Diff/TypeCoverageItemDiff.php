<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Diff;

use Sebb\QualityNotes\Types\TypeBucket;

final readonly class TypeCoverageItemDiff
{
    public float $percentageDelta;
    public int $typedDelta;
    public int $totalDelta;
    public ?int $mixedDelta;

    public function __construct(
        public string $name,
        public ItemChangeType $type,
        public ?TypeBucket $baseline,
        public ?TypeBucket $current,
    ) {
        $this->percentageDelta = $type->calculatePercentageDelta($baseline?->percentage, $current?->percentage);

        $this->typedDelta = ($current->typed ?? 0) - ($baseline->typed ?? 0);
        $this->totalDelta = ($current->total ?? 0) - ($baseline->total ?? 0);
        $this->mixedDelta = ($baseline?->mixed !== null && $current?->mixed !== null)
            ? $current->mixed - $baseline->mixed
            : null;
    }
}
