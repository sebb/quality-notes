<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Diff;

use Sebb\QualityNotes\Debt\DebtSummary;

final readonly class DebtDiff
{
    public ?int $projectDelta;

    /** @var array<string, int> */
    public array $toolDeltas;

    /**
     * @param array<string, DebtItemDiff> $changedItems
     */
    public function __construct(
        public DebtSummary $current,
        public ?DebtSummary $baseline = null,
        public ?string $baselineCommit = null,
        public array $changedItems = [],
        public int $commitsBehindTarget = 0,
    ) {
        if ($baseline !== null) {
            $this->projectDelta = $current->total - $baseline->total;
            $deltas = [];
            foreach ($current->tools as $tool => $summary) {
                $deltas[$tool] = $summary->total - ($baseline->tools[$tool]->total ?? 0);
            }
            ksort($deltas);
            $this->toolDeltas = $deltas;
        } else {
            $this->projectDelta = null;
            $this->toolDeltas = [];
        }
    }
}
