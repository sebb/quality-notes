<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Report;

final readonly class SortKey
{
    /**
     * @param list<int|float|string> $tieBreakers
     */
    public function __construct(
        public SortTier $tier,
        public array $tieBreakers,
    ) {
    }

    public function compareTo(self $other): int
    {
        return $this->tier->compareTo($other->tier) ?: ($this->tieBreakers <=> $other->tieBreakers);
    }
}
