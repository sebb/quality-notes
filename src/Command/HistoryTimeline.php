<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Command;

final readonly class HistoryTimeline
{
    /**
     * @param list<HistoryTimelineEntry> $rows
     */
    public function __construct(
        public array $rows,
        public bool $hasCoverage,
        public bool $hasComplexity,
        public bool $hasTypes,
        public bool $hasDebt,
    ) {
    }
}
