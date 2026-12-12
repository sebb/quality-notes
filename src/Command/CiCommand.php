<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Command;

use InvalidArgumentException;
use Sebb\QualityNotes\Ci\CiContext;
use Sebb\QualityNotes\Ci\CiContextResolver;
use Sebb\QualityNotes\Ci\CiMode;
use Sebb\QualityNotes\Ci\CiProvider;
use Sebb\QualityNotes\Command\Input\BaselineInput;
use Sebb\QualityNotes\Command\Input\GitNotesInput;
use Sebb\QualityNotes\Command\Input\MetricSourceInput;
use Sebb\QualityNotes\Command\Input\QualityGatesInput;
use Sebb\QualityNotes\Diff\QualityComparator;
use Sebb\QualityNotes\Diff\QualityGates;
use Sebb\QualityNotes\Git\BaselineResolutionStrategy;
use Sebb\QualityNotes\Git\GitRemoteAuth;
use Sebb\QualityNotes\Snapshot\QualitySnapshot;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\MapInput;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'ci',
    description: 'Run code quality comparison, reporting, and note recording for CI pipelines.',
)]
final readonly class CiCommand
{
    public function __construct(
        private ConsoleIo $io,
        private CommandRuntimeFactory $runtimeFactory,
        private QualityComparator $comparator,
        private CiContextResolver $contextResolver,
        private CiReportPublisher $reportPublisher,
        private NoteRecorder $noteRecorder,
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
        #[Option(description: 'CI execution mode: "auto", "compare", or "record"')]
        CiMode $mode = CiMode::Auto,
        #[Option(description: 'CI provider: "auto", "gitlab", "github", or "generic"')]
        CiProvider $provider = CiProvider::Auto,
        #[Option(description: 'Base branch name to compare against and record on in auto mode', shortcut: 'b')]
        ?string $baseBranch = null,
        #[Option(description: 'Baseline resolution strategy: "merge-base" or "direct" (default: "merge-base")', shortcut: 's')]
        ?BaselineResolutionStrategy $strategy = null,
        #[Option(description: 'Push recorded quality notes back to the remote repository', shortcut: 'p')]
        bool $push = true,
        #[Option(description: 'Post or update a sticky quality report comment on pull/merge requests (cannot be used with --mode=record)')]
        bool $comment = false,
        #[Option(description: 'Write the Markdown quality report to a file (cannot be used with --mode=record)')]
        ?string $markdownOut = null,
        #[Option(description: 'Write a GitLab Code Quality (CodeClimate JSON) report to a file (cannot be used with --mode=record)')]
        ?string $gitlabCodequality = null,
        #[Option(description: 'Write a SARIF 2.1.0 report to a file (cannot be used with --mode=record)')]
        ?string $sarif = null,
        #[Option(description: 'Emit GitHub Actions workflow command annotations (::warning / ::error) for quality findings (cannot be used with --mode=record)')]
        bool $githubAnnotations = false,
    ): int {
        return $this->io->run($output, function (OutputInterface $errorOutput) use (
            $output,
            $sources,
            $baselines,
            $gitNotes,
            $gatesInput,
            $mode,
            $provider,
            $baseBranch,
            $strategy,
            $push,
            $comment,
            $markdownOut,
            $gitlabCodequality,
            $sarif,
            $githubAnnotations,
        ): int {
            $shouldCompare = $mode === CiMode::Auto || $mode === CiMode::Compare;
            $this->assertNoCompareOnlyReportingFlagsInRecordMode($shouldCompare, $gitlabCodequality, $sarif, $markdownOut, $comment, $githubAnnotations);

            $runtime = $this->runtimeFactory->createForWorkspace($gitNotes, $sources->workspace);
            $gates = $runtime->config->resolveGates($gatesInput->toQualityGates());
            $effectiveBaseBranch = $runtime->config->resolveBaseBranch($baseBranch);
            $effectiveStrategy = $runtime->config->resolveStrategy($strategy);
            $effectiveMarkdownOut = $runtime->config->resolveMarkdownOut($markdownOut);
            $effectiveGitlabCodequality = $runtime->config->resolveGitlabCodequality($gitlabCodequality);
            $effectiveSarif = $runtime->config->resolveSarif($sarif);

            $snapshot = $this->runtimeFactory->collectSnapshot(
                $runtime,
                $sources,
                $baselines,
                $shouldCompare
                    ? static function (bool $hasClover, bool $hasSource, bool $hasDebt) use ($gates): void {
                        $gates->validate($hasClover, $hasSource, $hasDebt);
                    }
                : null,
            );

            $context = $this->contextResolver->resolve($provider, $effectiveBaseBranch, remote: $runtime->remote);
            $shouldRecord = $mode === CiMode::Record || ($mode === CiMode::Auto && $context->isDefaultBranchPush);
            $remoteAuth = $context->buildGitRemoteAuth($runtime->storage->getRemoteUrl($runtime->remote));

            $this->reportPublisher->warnIgnoredRecordOutputs(
                $shouldCompare,
                $effectiveMarkdownOut,
                $effectiveGitlabCodequality,
                $effectiveSarif,
                $context->provider,
                $errorOutput,
            );

            if ($shouldCompare && !$this->compareAndPublish(
                $runtime,
                $snapshot,
                $gates,
                $context,
                $effectiveStrategy,
                $gitNotes->fetch,
                $remoteAuth,
                $effectiveMarkdownOut,
                $comment,
                $effectiveGitlabCodequality,
                $effectiveSarif,
                $githubAnnotations,
                $output,
                $errorOutput,
            )) {
                return Command::FAILURE;
            }

            if ($shouldRecord) {
                $this->noteRecorder->record(
                    $runtime->storage,
                    $snapshot,
                    'HEAD',
                    $runtime->ref,
                    $runtime->remote,
                    $gitNotes->fetch && !$shouldCompare,
                    $push,
                    $output,
                    $context->fallbackAuthor,
                    $remoteAuth,
                );
            }

            return Command::SUCCESS;
        });
    }

    private function compareAndPublish(
        CommandRuntime $runtime,
        QualitySnapshot $snapshot,
        QualityGates $gates,
        CiContext $context,
        BaselineResolutionStrategy $strategy,
        bool $fetch,
        ?GitRemoteAuth $remoteAuth,
        ?string $markdownOut,
        bool $comment,
        ?string $gitlabCodequality,
        ?string $sarif,
        bool $githubAnnotations,
        OutputInterface $output,
        OutputInterface $errorOutput,
    ): bool {
        if ($fetch) {
            $runtime->storage->fetchBranchRef($context->baseBranch, $runtime->remote, $remoteAuth);
            $runtime->storage->fetchNotes($runtime->ref, $runtime->remote, $context->fallbackAuthor, $remoteAuth);
        }

        $baseRef = sprintf('%s/%s', $runtime->remote, $context->baseBranch);
        $qualityDiff = $this->comparator->compare($snapshot, $runtime->storage, $baseRef, $strategy, $runtime->ref);

        return $this->reportPublisher->publishCompareReports(
            $qualityDiff,
            $gates,
            $context,
            $markdownOut,
            $comment,
            $gitlabCodequality,
            $sarif,
            $githubAnnotations,
            $output,
            $errorOutput,
        );
    }

    private function assertNoCompareOnlyReportingFlagsInRecordMode(
        bool $shouldCompare,
        ?string $gitlabCodequality,
        ?string $sarif,
        ?string $markdownOut,
        bool $comment,
        bool $githubAnnotations,
    ): void {
        if ($shouldCompare) {
            return;
        }

        $disallowed = array_values(array_filter([
            $gitlabCodequality !== null ? '--gitlab-codequality' : null,
            $sarif !== null ? '--sarif' : null,
            $markdownOut !== null ? '--markdown-out' : null,
            $comment ? '--comment' : null,
            $githubAnnotations ? '--github-annotations' : null,
        ]));

        if ($disallowed !== []) {
            throw new InvalidArgumentException(sprintf('%s cannot be used with --mode=record.', implode(', ', $disallowed)));
        }
    }
}
