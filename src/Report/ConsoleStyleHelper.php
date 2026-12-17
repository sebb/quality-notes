<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Report;

use Sebb\QualityNotes\Diff\ItemChangeType;
use Symfony\Component\Console\Formatter\OutputFormatter;

final readonly class ConsoleStyleHelper
{
    public function escape(string $value): string
    {
        return OutputFormatter::escape($value);
    }

    public function formatBaselineReference(?string $baselineCommit, int $commitsBehind): string
    {
        $shortCommit = $baselineCommit !== null ? $this->escape(substr($baselineCommit, 0, 7)) : 'unknown';
        $behindNote = $commitsBehind > 0
            ? sprintf(' (%d commit%s behind target)', $commitsBehind, $commitsBehind === 1 ? '' : 's')
            : '';

        return sprintf('<comment>%s</comment>%s', $shortCommit, $behindNote);
    }

    public function formatCountRatio(
        ItemChangeType $type,
        float $percentageDelta,
        ?int $baseCount,
        ?int $baseTotal,
        ?int $currCount,
        ?int $currTotal,
    ): string {
        if ($currCount === null || $currTotal === null) {
            return sprintf('was %d/%d', $baseCount ?? 0, $baseTotal ?? 0);
        }

        if (
            $type === ItemChangeType::Modified
            && $percentageDelta === 0.0
            && $baseCount !== null
            && $baseTotal !== null
            && ($baseCount !== $currCount || $baseTotal !== $currTotal)
        ) {
            return sprintf('%d/%d → %d/%d', $baseCount, $baseTotal, $currCount, $currTotal);
        }

        return sprintf('%d/%d', $currCount, $currTotal);
    }

    public function formatChangeStatus(ItemChangeType $type, int $direction, bool $isWarning = false): string
    {
        return match ($type) {
            ItemChangeType::Added => $isWarning ? '<fg=yellow>NEW (LOW)</>' : '<fg=green>NEW</>',
            ItemChangeType::Removed => '<fg=yellow>REMOVED</>',
            ItemChangeType::Modified => match (true) {
                $direction < 0 => '<fg=red>CHANGED</>',
                $direction > 0 => '<fg=green>CHANGED</>',
                default => '<fg=gray>UNCHANGED</>',
            },
        };
    }

    public function formatItemPercentDelta(ItemChangeType $type, float $delta, bool $isWarning = false): string
    {
        return match ($type) {
            ItemChangeType::Added => $isWarning ? '<fg=yellow>low</>' : '<fg=green>new</>',
            ItemChangeType::Removed => '<fg=yellow>removed</>',
            ItemChangeType::Modified => $this->formatColoredPercentDelta($delta),
        };
    }

    public function formatColoredPercentDelta(float $delta): string
    {
        if ($delta > 0.0) {
            return sprintf('<fg=green>+%.2f%%</>', $delta);
        }

        if ($delta < 0.0) {
            return sprintf('<fg=red>%.2f%%</>', $delta);
        }

        return '<fg=gray>unchanged</>';
    }

    public function formatFlatMaxComplexityDelta(float $avgDelta, int $hotspotsDelta = 0): string
    {
        $parts = [];
        if ($avgDelta !== 0.0) {
            $parts[] = 'avg ' . $this->formatColoredFloatDelta($avgDelta, lowerIsBetter: true);
        }
        if ($hotspotsDelta !== 0) {
            $parts[] = 'hotspots ' . $this->formatColoredIntDelta($hotspotsDelta, lowerIsBetter: true);
        }

        return implode(', ', $parts);
    }

    public function formatColoredFloatDelta(float $delta, bool $lowerIsBetter = false): string
    {
        if ($delta === 0.0) {
            return '<fg=gray>0.00</>';
        }

        $isGood = $lowerIsBetter ? $delta < 0.0 : $delta > 0.0;
        $color = $isGood ? 'green' : 'red';
        $sign = $delta > 0.0 ? '+' : '';

        return sprintf('<fg=%s>%s%.2f</>', $color, $sign, $delta);
    }

    public function formatColoredIntDelta(int $delta, bool $lowerIsBetter = false): string
    {
        if ($delta === 0) {
            return '<fg=gray>0</>';
        }

        $isGood = $lowerIsBetter ? $delta < 0 : $delta > 0;
        $color = $isGood ? 'green' : 'red';
        $sign = $delta > 0 ? '+' : '';

        return sprintf('<fg=%s>%s%d</>', $color, $sign, $delta);
    }
}
