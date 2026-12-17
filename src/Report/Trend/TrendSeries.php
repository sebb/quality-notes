<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Report\Trend;

final readonly class TrendSeries
{
    /**
     * @param list<int|float|null> $values
     */
    public function __construct(
        public string $label,
        public string $color,
        public array $values,
        public bool $dashed = false,
    ) {
    }
}
