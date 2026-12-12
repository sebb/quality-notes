<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Command;

use Sebb\QualityNotes\Ci\CiContext;
use Sebb\QualityNotes\Ci\CiProvider;
use Sebb\QualityNotes\Ci\CommentAction;
use Sebb\QualityNotes\Ci\CommentPublisherInterface;
use Sebb\QualityNotes\Diff\QualityDiff;
use Sebb\QualityNotes\Diff\QualityGates;
use Sebb\QualityNotes\Report\ConsoleFormatter;
use Sebb\QualityNotes\Report\GitHubAnnotationsFormatter;
use Sebb\QualityNotes\Report\MarkdownFormatter;
use Sebb\QualityNotes\Report\ReportFileWriter;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Contracts\Service\ServiceProviderInterface;
use Throwable;

final readonly class CiReportPublisher
{
    /**
     * @param ServiceProviderInterface<CommentPublisherInterface> $commentPublishers
     */
    public function __construct(
        private ConsoleFormatter $consoleFormatter,
        private MarkdownFormatter $markdownFormatter,
        private GitHubAnnotationsFormatter $gitHubAnnotationsFormatter,
        private FindingReportExporter $findingReportExporter,
        private ReportFileWriter $fileWriter,
        private ConsoleIo $io,
        #[AutowireLocator('quality_notes.comment_publisher', indexAttribute: 'key')]
        private ServiceProviderInterface $commentPublishers,
    ) {
    }

    public function warnIgnoredRecordOutputs(
        bool $shouldCompare,
        ?string $markdownOut,
        ?string $gitlabCodequality,
        ?string $sarif,
        CiProvider $provider,
        OutputInterface $errorOutput,
    ): void {
        if ($shouldCompare) {
            return;
        }

        $ignored = array_values(array_filter([
            $markdownOut !== null ? 'markdownOut' : null,
            $gitlabCodequality !== null ? 'gitlabCodequality' : null,
            $sarif !== null ? 'sarif' : null,
        ]));

        if ($ignored !== []) {
            $this->io->warning(
                $errorOutput,
                sprintf('Ignoring configured report output(s) (%s) in --mode=record.', implode(', ', $ignored)),
                $provider,
            );
        }
    }

    public function publishCompareReports(
        QualityDiff $qualityDiff,
        QualityGates $gates,
        CiContext $context,
        ?string $markdownOut,
        bool $comment,
        ?string $gitlabCodequality,
        ?string $sarif,
        bool $githubAnnotations,
        OutputInterface $output,
        OutputInterface $errorOutput,
    ): bool {
        $threshold = $gates->effectiveNewFileCoverageThreshold();

        $this->consoleFormatter->render($qualityDiff, $output, $threshold);
        $this->writeMarkdownOutputs(
            $qualityDiff,
            $threshold,
            $markdownOut,
            $comment,
            $context,
            $output,
            $errorOutput,
        );

        if ($gitlabCodequality !== null) {
            $this->findingReportExporter->exportGitLabCodeQuality(
                $gitlabCodequality,
                $qualityDiff,
                $threshold,
                $errorOutput,
                $context->provider,
            );
        }

        foreach ($gates->warnings($qualityDiff) as $warning) {
            $this->io->warning($errorOutput, $warning, $context->provider);
        }

        if ($sarif !== null) {
            $this->findingReportExporter->exportSarif(
                $sarif,
                $qualityDiff,
                $threshold,
                $errorOutput,
                $context->provider,
            );
        }

        $this->writeGitHubAnnotations(
            $qualityDiff,
            $threshold,
            $githubAnnotations,
            $context->provider,
            $output,
            $errorOutput,
        );

        $gateFailure = $gates->evaluate($qualityDiff);
        if ($gateFailure !== null) {
            $this->io->error($errorOutput, $gateFailure);

            return false;
        }

        return true;
    }

    private function writeMarkdownOutputs(
        QualityDiff $qualityDiff,
        float $threshold,
        ?string $markdownOut,
        bool $comment,
        CiContext $context,
        OutputInterface $output,
        OutputInterface $errorOutput,
    ): void {
        $shouldEmit = $markdownOut !== null
            || $context->stepSummaryPath !== null
            || ($comment && $context->pullRequestId !== null);

        if (!$shouldEmit) {
            return;
        }

        $markdown = $this->markdownFormatter->format($qualityDiff, $threshold);

        if ($markdownOut !== null) {
            $this->fileWriter->write($markdownOut, $markdown, 'Markdown report');
        }

        if ($context->stepSummaryPath !== null) {
            $this->appendStepSummary($context->stepSummaryPath, $markdown, $context->provider, $errorOutput);
        }

        if ($comment && $context->pullRequestId !== null) {
            $this->publishStickyComment($context, $markdown, $output, $errorOutput);
        }
    }

    private function appendStepSummary(
        string $stepSummaryPath,
        string $markdown,
        CiProvider $provider,
        OutputInterface $errorOutput,
    ): void {
        try {
            $this->fileWriter->append($stepSummaryPath, $markdown, 'step summary');
        } catch (Throwable) {
            $this->io->warning(
                $errorOutput,
                sprintf('Failed to append quality report to step summary "%s".', $stepSummaryPath),
                $provider,
            );
        }
    }

    private function publishStickyComment(
        CiContext $context,
        string $markdown,
        OutputInterface $output,
        OutputInterface $errorOutput,
    ): void {
        if (!$this->commentPublishers->has($context->provider->value)) {
            $this->io->warning(
                $errorOutput,
                sprintf('No comment publisher is configured for CI provider "%s".', $context->provider->value),
                $context->provider,
            );

            return;
        }

        $publisher = $this->commentPublishers->get($context->provider->value);

        try {
            $action = $publisher->publish($context, $markdown);
            $noun = $context->provider === CiProvider::GitLab ? 'MR' : 'PR';
            $verb = $action === CommentAction::Updated ? 'Updated' : 'Posted';
            $output->writeln(sprintf('<info>%s %s #%s quality comment.</info>', $verb, $noun, (string) $context->pullRequestId));
        } catch (Throwable $e) {
            $this->io->warning($errorOutput, $e->getMessage(), $context->provider);
        }
    }

    private function writeGitHubAnnotations(
        QualityDiff $qualityDiff,
        float $threshold,
        bool $githubAnnotations,
        CiProvider $provider,
        OutputInterface $output,
        OutputInterface $errorOutput,
    ): void {
        if (!$githubAnnotations) {
            return;
        }

        if ($provider !== CiProvider::GitHub) {
            $this->io->warning(
                $errorOutput,
                sprintf('Skipping --github-annotations because CI provider is "%s" (expected "github").', $provider->value),
                $provider,
            );

            return;
        }

        $report = $this->gitHubAnnotationsFormatter->format($qualityDiff, $threshold);
        if ($report->skippedNonRelativePaths > 0) {
            $this->io->warning(
                $errorOutput,
                sprintf('Skipped %d GitHub Actions annotation(s) with non-repository-relative paths (check --workspace or --clover-root).', $report->skippedNonRelativePaths),
                $provider,
            );
        }

        foreach ($report->lines as $line) {
            $output->writeln($line, OutputInterface::OUTPUT_RAW);
        }
    }
}
