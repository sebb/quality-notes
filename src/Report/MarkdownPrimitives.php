<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Report;

use Sebb\QualityNotes\Complexity\ComplexitySummary;
use Sebb\QualityNotes\Coverage\ItemMetrics;

final readonly class MarkdownPrimitives
{
    public function escapeTableCell(string $value): string
    {
        return str_replace('|', '\|', $value);
    }

    public function formatTrendBadge(int $direction, bool $lowerIsBetter = false): string
    {
        $score = $lowerIsBetter ? -$direction : $direction;

        return match (true) {
            $score > 0 => ReportIcon::Improved->value,
            $score < 0 => ReportIcon::Regressed->value,
            default => ReportIcon::Unchanged->value,
        };
    }

    public function formatFloatDeltaBadge(
        ?float $delta,
        string $suffix = '%',
        bool $lowerIsBetter = false,
        string $missingBaselineText = ReportIcon::Added->value . ' No baseline',
    ): string {
        if ($delta === null) {
            return $missingBaselineText;
        }

        if ($delta === 0.0) {
            return $this->formatTrendBadge(0) . ' Unchanged';
        }

        return sprintf(
            '%s **%s%s**',
            $this->formatTrendBadge($delta <=> 0.0, $lowerIsBetter),
            $this->formatSignedFloat($delta),
            $suffix,
        );
    }

    public function formatSignedInt(int $delta): string
    {
        return sprintf('%s%d', $delta > 0 ? '+' : '', $delta);
    }

    public function formatSignedFloat(float $delta): string
    {
        return sprintf('%s%.2f', $delta > 0.0 ? '+' : '', $delta);
    }

    public function formatBehindSuffix(int $commitsBehind): string
    {
        if ($commitsBehind <= 0) {
            return '';
        }

        return sprintf(' *(%d commit%s behind target)*', $commitsBehind, $commitsBehind === 1 ? '' : 's');
    }

    /**
     * @param list<string> $lines
     * @param list<string> $contentLines
     *
     * @return list<string>
     */
    public function appendCollapsibleSection(array $lines, string $title, int $itemCount, array $contentLines): array
    {
        $lines[] = '';
        $lines[] = '<details>';
        $lines[] = sprintf('<summary><strong>%s</strong> (%d)</summary>', $title, $itemCount);
        $lines[] = '';
        array_push($lines, ...$contentLines);
        $lines[] = '';
        $lines[] = '</details>';

        return $lines;
    }

    public function formatModifiedRatio(
        ?int $baseNum,
        ?int $baseDen,
        int $currNum,
        int $currDen,
        bool $showTransition,
    ): string {
        if ($showTransition && $baseNum !== null && $baseDen !== null && ($baseNum !== $currNum || $baseDen !== $currDen)) {
            return sprintf('%d/%d → %d/%d', $baseNum, $baseDen, $currNum, $currDen);
        }

        return sprintf('%d/%d', $currNum, $currDen);
    }

    public function formatInlineMixed(?int $mixed): string
    {
        return ($mixed ?? 0) > 0 ? sprintf(', %d mixed', $mixed) : '';
    }

    public function formatCrapHotspotsSuffix(?int $hotspots, string $prefix = ' '): string
    {
        if (($hotspots ?? 0) <= 0) {
            return '';
        }

        return sprintf('%s(%d > %d)', $prefix, $hotspots, (int) ItemMetrics::CRAP_HOTSPOT_THRESHOLD);
    }

    public function formatCognitiveHotspotsSuffix(?int $hotspots): string
    {
        if (($hotspots ?? 0) <= 0) {
            return '';
        }

        return sprintf(' (%d > %d)', $hotspots, ComplexitySummary::COGNITIVE_HOTSPOT_THRESHOLD);
    }
}
