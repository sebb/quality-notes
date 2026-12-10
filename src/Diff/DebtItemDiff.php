<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Diff;

final readonly class DebtItemDiff
{
    public int $delta;

    public function __construct(
        public string $name,
        public ItemChangeType $type,
        public ?int $baseline,
        public ?int $current,
    ) {
        $this->delta = ($current ?? 0) - ($baseline ?? 0);
    }
}
