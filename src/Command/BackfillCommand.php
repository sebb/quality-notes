<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Command;

use Sebb\QualityNotes\Command\Input\BaselineInput;
use Sebb\QualityNotes\Command\Input\GitNotesInput;
use Sebb\QualityNotes\Command\Input\HistoryTargetInput;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\MapInput;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'backfill',
    description: 'Backfill missing quality notes on recent commits or a commit range using a temporary Git worktree.',
)]
final readonly class BackfillCommand
{
    public function __construct(
        private ConsoleIo $io,
        private CommandRuntimeFactory $runtimeFactory,
        private BackfillTargetSelector $targetSelector,
        private BackfillRunner $backfillRunner,
    ) {
    }

    /**
     * @param list<string> $source
     */
    public function __invoke(
        OutputInterface $output,
        #[MapInput]
        HistoryTargetInput $targetInput,
        #[MapInput]
        BaselineInput $baselines,
        #[MapInput]
        GitNotesInput $gitNotes,
        #[Option(description: 'PHP source file or directory to analyze for complexity and type coverage without running tests (repeatable)')]
        array $source = [],
        #[Option(description: 'Shell command to generate the Clover XML file in the worktree (defaults to PHPUnit when --source is not used)', shortcut: 'c')]
        ?string $command = null,
        #[Option(description: 'Relative path to the Clover XML file generated inside the worktree (default: "coverage.xml")')]
        ?string $clover = null,
        #[Option(description: 'Recompute and overwrite commits that already have the requested quality sections', shortcut: 'f')]
        bool $force = false,
        #[Option(description: 'Push the updated quality notes ref to the remote repository after backfilling', shortcut: 'p')]
        bool $push = false,
    ): int {
        return $this->io->run($output, function () use (
            $output,
            $targetInput,
            $baselines,
            $gitNotes,
            $source,
            $command,
            $clover,
            $force,
            $push,
        ): int {
            $runtime = $this->runtimeFactory->createForBackfill($gitNotes);
            $repositoryRoot = $runtime->repositoryRoot ?? $runtime->storage->getRepositoryRoot();
            $effectiveSource = $runtime->config->resolveSource($source);
            $effectiveBaselines = $runtime->config->resolveBaselines($baselines->toBaselinesByTool());
            $effectiveClover = $runtime->config->resolveBackfillClover($clover);

            $normalizedBaselinesByTool = $this->targetSelector->normalizeBaselinesByTool($effectiveBaselines, $repositoryRoot);
            $runAst = $effectiveSource !== [];
            $runDebt = $normalizedBaselinesByTool !== [];
            $runCoverage = (!$runAst && !$runDebt) || $command !== null;
            $coverageCommand = $command ?? BackfillRunner::DEFAULT_COVERAGE_COMMAND;

            $target = HistoryTarget::fromInput($targetInput);
            $normalizedSources = $runAst ? $this->targetSelector->normalizeSourcePaths($effectiveSource, $repositoryRoot) : [];

            if ($gitNotes->fetch) {
                $runtime->storage->fetchNotes($runtime->ref, $runtime->remote);
            }

            $entries = $runtime->storage->getHistory($target->limit, $target->revisionRange, $runtime->ref, !$force);
            if ($entries === []) {
                $output->writeln('<comment>No commits found.</comment>');

                return Command::SUCCESS;
            }

            $targets = $this->targetSelector->selectTargets(
                $entries,
                $force,
                $runCoverage,
                $runAst,
                array_keys($normalizedBaselinesByTool),
            );

            $this->backfillRunner->run(
                $targets,
                $runtime->storage,
                $repositoryRoot,
                $runCoverage,
                $coverageCommand,
                $effectiveClover,
                $runAst,
                $normalizedSources,
                $runDebt,
                $normalizedBaselinesByTool,
                $runtime->ref,
                $runtime->remote,
                $push,
                $output,
            );

            return Command::SUCCESS;
        });
    }
}
