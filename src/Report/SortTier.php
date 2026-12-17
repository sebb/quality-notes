<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Report;

enum SortTier: int
{
    case Regression = 0;
    case NewLowCoverage = 1;
    case Added = 2;
    case Improvement = 3;
    case Neutral = 4;
    case Removed = 5;
    case RemovedEverywhere = 6;

    public function compareTo(self $other): int
    {
        return $this->value <=> $other->value;
    }

    /**
     * @param array{self, list<int|float|string>} $a
     * @param array{self, list<int|float|string>} $b
     */
    public static function compareKeys(array $a, array $b): int
    {
        return $a[0]->compareTo($b[0]) ?: ($a[1] <=> $b[1]);
    }
}
