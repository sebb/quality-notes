<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Diff;

enum ItemChangeType: string
{
    case Added = 'added';
    case Modified = 'modified';
    case Removed = 'removed';

    public function calculatePercentageDelta(?float $baselinePercentage, ?float $currentPercentage): float
    {
        $basePct = $baselinePercentage ?? 0.0;
        $currPct = $currentPercentage ?? 0.0;

        return match ($this) {
            self::Added => $currPct,
            self::Removed => -$basePct,
            self::Modified => round($currPct - $basePct, 2),
        };
    }
}
