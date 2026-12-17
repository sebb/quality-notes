<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Report;

use Sebb\QualityNotes\Diff\QualityDiff;

final readonly class MarkdownFormatter
{
    public function __construct(
        private MarkdownCoverageOnlyFormatter $coverageOnlyFormatter,
        private MarkdownSummaryFormatter $summaryFormatter,
        private MarkdownUnifiedTableFormatter $unifiedTableFormatter,
    ) {
    }

    public function format(QualityDiff $diff, float $newFileCoverageThreshold = 0.0): string
    {
        if ($diff->coverage !== null && $diff->complexity === null && $diff->types === null && $diff->debt === null) {
            return $this->coverageOnlyFormatter->format($diff->coverage, $newFileCoverageThreshold);
        }

        $lines = $this->summaryFormatter->formatLines($diff);
        $lines = $this->unifiedTableFormatter->appendLines($lines, $diff, $newFileCoverageThreshold);

        return implode("\n", $lines) . "\n";
    }
}
