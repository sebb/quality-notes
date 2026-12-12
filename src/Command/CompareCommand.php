<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Command;

use Sebb\QualityNotes\Command\Input\BaselineInput;
use Sebb\QualityNotes\Command\Input\GitNotesInput;
use Sebb\QualityNotes\Command\Input\MetricSourceInput;
use Sebb\QualityNotes\Command\Input\QualityGatesInput;
use Sebb\QualityNotes\Diff\QualityComparator;
use Sebb\QualityNotes\Git\BaselineResolutionStrategy;
use Sebb\QualityNotes\Report\ConsoleFormatter;
use Sebb\QualityNotes\Report\JsonFormatter;
use Sebb\QualityNotes\Report\MarkdownFormatter;
use Sebb\QualityNotes\Report\ReportFormat;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\MapInput;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'compare',
    description: 'Compare current code quality metrics against a baseline stored in Git notes.',
)]
final readonly class CompareCommand
{
    public function __construct(
        private ConsoleIo $io,
        private CommandRuntimeFactory $runtimeFactory,
        private QualityComparator $comparator,
        private ConsoleFormatter $consoleFormatter,
        private MarkdownFormatter $markdownFormatter,
        private JsonFormatter $jsonFormatter,
        private FindingReportExporter $findingReportExporter,
    ) {
    }

    public function __invoke(
        OutputInterface $output,
        #[MapInput]
        MetricSourceInput $sources,
        #[MapInput]
        BaselineInput $baselines,
        #[MapInput]
        GitNotesInput $gitNotes,
        #[MapInput]
        QualityGatesInput $gatesInput,
        #[Option(description: 'Base branch or commit reference to compare against (default: "<remote>/main")', shortcut: 'b')]
        ?string $base = null,
        #[Option(description: 'Baseline resolution strategy: "merge-base" or "direct" (default: "merge-base")', shortcut: 's')]
        ?BaselineResolutionStrategy $strategy = null,
        #[Option(description: 'Output format: "console", "markdown", or "json"', shortcut: 'f')]
        ReportFormat $format = ReportFormat::Console,
        #[Option(description: 'Write a GitLab Code Quality (CodeClimate JSON) report to a file')]
        ?string $gitlabCodequality = null,
        #[Option(description: 'Write a SARIF 2.1.0 report to a file')]
        ?string $sarif = null,
    ): int {
        return $this->io->run($output, function (OutputInterface $errorOutput) use (
            $output,
            $sources,
            $baselines,
            $gitNotes,
            $gatesInput,
            $base,
            $strategy,
            $format,
            $gitlabCodequality,
            $sarif,
        ): int {
            $runtime = $this->runtimeFactory->createForWorkspace($gitNotes, $sources->workspace);
            $gates = $runtime->config->resolveGates($gatesInput->toQualityGates());
            $effectiveBase = $runtime->config->resolveCompareBase($base, $runtime->remote);
            $effectiveStrategy = $runtime->config->resolveStrategy($strategy);
            $effectiveGitlabCodequality = $runtime->config->resolveGitlabCodequality($gitlabCodequality);
            $effectiveSarif = $runtime->config->resolveSarif($sarif);

            $snapshot = $this->runtimeFactory->collectSnapshot(
                $runtime,
                $sources,
                $baselines,
                static function (bool $hasClover, bool $hasSource, bool $hasDebt) use ($gates): void {
                    $gates->validate($hasClover, $hasSource, $hasDebt);
                },
            );

            if ($gitNotes->fetch) {
                $runtime->storage->fetchNotes($runtime->ref, $runtime->remote);
            }

            $qualityDiff = $this->comparator->compare($snapshot, $runtime->storage, $effectiveBase, $effectiveStrategy, $runtime->ref);
            $threshold = $gates->effectiveNewFileCoverageThreshold();

            match ($format) {
                ReportFormat::Console => $this->consoleFormatter->render($qualityDiff, $output, $threshold),
                ReportFormat::Markdown => $output->write($this->markdownFormatter->format($qualityDiff, $threshold)),
                ReportFormat::Json => $output->write($this->jsonFormatter->format($qualityDiff)),
            };

            if ($effectiveGitlabCodequality !== null) {
                $this->findingReportExporter->exportGitLabCodeQuality($effectiveGitlabCodequality, $qualityDiff, $threshold, $errorOutput);
            }

            if ($effectiveSarif !== null) {
                $this->findingReportExporter->exportSarif($effectiveSarif, $qualityDiff, $threshold, $errorOutput);
            }

            foreach ($gates->warnings($qualityDiff) as $warning) {
                $this->io->warning($errorOutput, $warning);
            }

            $gateFailure = $gates->evaluate($qualityDiff);
            if ($gateFailure !== null) {
                $this->io->error($errorOutput, $gateFailure);

                return Command::FAILURE;
            }

            return Command::SUCCESS;
        });
    }
}
