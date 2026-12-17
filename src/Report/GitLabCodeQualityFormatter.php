<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Report;

use Sebb\QualityNotes\Diff\QualityDiff;

final readonly class GitLabCodeQualityFormatter
{
    public function __construct(
        private CodeQualityFindingCollector $collector,
    ) {
    }

    public function format(QualityDiff $diff, float $newFileCoverageThreshold = 0.0): CodeQualityReport
    {
        $collection = $this->collector->collect($diff, $newFileCoverageThreshold);
        $entries = array_map($this->buildEntry(...), $collection->findings);

        return new CodeQualityReport(
            json: json_encode($entries, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n",
            skippedNonRelativePaths: $collection->skippedNonRelativePaths,
        );
    }

    /**
     * @return array{
     *     description: string,
     *     check_name: string,
     *     fingerprint: string,
     *     severity: string,
     *     location: array{path: string, lines: array{begin: int}}
     * }
     */
    private function buildEntry(CodeQualityFinding $finding): array
    {
        return [
            'description' => $finding->description,
            'check_name' => $finding->checkName,
            'fingerprint' => $finding->fingerprint,
            'severity' => $finding->severity->value,
            'location' => [
                'path' => $finding->path,
                'lines' => [
                    'begin' => $finding->line,
                ],
            ],
        ];
    }
}
