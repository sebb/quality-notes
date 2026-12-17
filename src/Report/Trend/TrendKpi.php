<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Report\Trend;

final readonly class TrendKpi
{
    public function __construct(
        public string $label,
        public string $latestDisplay,
        public ?string $deltaDisplay,
        public string $trendClass,
    ) {
    }
}
