<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Command;

use Sebb\QualityNotes\Ci\CiProvider;
use Sebb\QualityNotes\Diff\QualityDiff;
use Sebb\QualityNotes\Report\CodeQualityReport;
use Sebb\QualityNotes\Report\GitLabCodeQualityFormatter;
use Sebb\QualityNotes\Report\ReportFileWriter;
use Sebb\QualityNotes\Report\SarifFormatter;
use Symfony\Component\Console\Output\OutputInterface;

final readonly class FindingReportExporter
{
    public function __construct(
        private GitLabCodeQualityFormatter $gitLabCodeQualityFormatter,
        private SarifFormatter $sarifFormatter,
        private ReportFileWriter $fileWriter,
        private ConsoleIo $io,
    ) {
    }

    public function exportGitLabCodeQuality(
        string $path,
        QualityDiff $diff,
        float $newFileCoverageThreshold,
        OutputInterface $errorOutput,
        ?CiProvider $provider = null,
    ): void {
        $this->writeFindingReport(
            $path,
            $this->gitLabCodeQualityFormatter->format($diff, $newFileCoverageThreshold),
            'GitLab Code Quality report',
            'GitLab Code Quality',
            $errorOutput,
            $provider,
        );
    }

    public function exportSarif(
        string $path,
        QualityDiff $diff,
        float $newFileCoverageThreshold,
        OutputInterface $errorOutput,
        ?CiProvider $provider = null,
    ): void {
        $this->writeFindingReport(
            $path,
            $this->sarifFormatter->format($diff, $newFileCoverageThreshold),
            'SARIF report',
            'SARIF',
            $errorOutput,
            $provider,
        );
    }

    private function writeFindingReport(
        string $path,
        CodeQualityReport $report,
        string $reportLabel,
        string $findingLabel,
        OutputInterface $errorOutput,
        ?CiProvider $provider,
    ): void {
        $this->fileWriter->write($path, $report->json, $reportLabel);

        if ($report->skippedNonRelativePaths > 0) {
            $this->io->warning(
                $errorOutput,
                sprintf(
                    'Skipped %d %s finding(s) with non-repository-relative paths (check --workspace or --clover-root).',
                    $report->skippedNonRelativePaths,
                    $findingLabel,
                ),
                $provider,
            );
        }
    }
}
