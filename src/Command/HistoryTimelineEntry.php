<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Command;

use Sebb\QualityNotes\Complexity\ComplexitySummary;
use Sebb\QualityNotes\Coverage\CoverageSummary;
use Sebb\QualityNotes\Debt\DebtSummary;
use Sebb\QualityNotes\Git\HistoryEntry;
use Sebb\QualityNotes\Types\TypeCoverageSummary;

final readonly class HistoryTimelineEntry
{
    public function __construct(
        public HistoryEntry $entry,
        public ?CoverageSummary $previousCoverage = null,
        public ?ComplexitySummary $previousComplexity = null,
        public ?TypeCoverageSummary $previousTypes = null,
        public ?DebtSummary $previousDebt = null,
    ) {
    }
}
