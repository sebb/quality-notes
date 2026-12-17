<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Report\Trend;

final readonly class TrendReport
{
    /**
     * @param list<TrendPoint> $points
     * @param list<TrendKpi>   $kpis
     */
    public function __construct(
        public string $title,
        public string $revisionRange,
        public array $points,
        public array $kpis,
        public bool $hasCoverage,
        public bool $hasCrap,
        public bool $hasComplexity,
        public bool $hasTypes,
        public bool $hasMixed,
        public bool $hasDebt,
    ) {
    }

    public function hasAnyMetrics(): bool
    {
        return $this->hasCoverage
            || $this->hasCrap
            || $this->hasComplexity
            || $this->hasTypes
            || $this->hasMixed
            || $this->hasDebt;
    }
}
