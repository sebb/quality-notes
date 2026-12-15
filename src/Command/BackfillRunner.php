<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Command;

use Sebb\QualityNotes\Debt\BaselineDebtCollector;
use Sebb\QualityNotes\Debt\DebtSummary;
use Sebb\QualityNotes\Git\GitNotesStorage;
use Sebb\QualityNotes\Git\HistoryEntry;
use Sebb\QualityNotes\Snapshot\QualitySnapshot;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

final readonly class BackfillRunner
{
    public const string DEFAULT_COVERAGE_COMMAND = 'XDEBUG_MODE=coverage vendor/bin/phpunit --coverage-clover=coverage.xml';

    public function __construct(
        private WorktreeRunner $worktreeRunner,
        private BaselineDebtCollector $baselineDebtCollector,
        private NoteRecorder $noteRecorder,
    ) {
    }

    /**
     * @param list<HistoryEntry>          $targets
     * @param list<string>                $normalizedSources
     * @param array<string, list<string>> $normalizedBaselinesByTool
     */
    public function run(
        array $targets,
        GitNotesStorage $storage,
        string $repositoryRoot,
        bool $runCoverage,
        string $coverageCommand,
        string $clover,
        bool $runAst,
        array $normalizedSources,
        bool $runDebt,
        array $normalizedBaselinesByTool,
        string $ref,
        string $remote,
        bool $push,
        OutputInterface $output,
    ): void {
        if ($targets === []) {
            $output->writeln('<info>All inspected commits already have quality notes.</info>');

            if ($push) {
                $this->noteRecorder->push($storage, $ref, $remote, $output);
            }

            return;
        }

        $recordedCount = 0;
        foreach ($targets as $entry) {
            if ($this->backfillCommit(
                $entry,
                $storage,
                $repositoryRoot,
                $runCoverage,
                $coverageCommand,
                $clover,
                $runAst,
                $normalizedSources,
                $runDebt,
                $normalizedBaselinesByTool,
                $ref,
                $output,
            )) {
                ++$recordedCount;
            }
        }

        if ($push && $recordedCount > 0) {
            $this->noteRecorder->push($storage, $ref, $remote, $output);
        }
    }

    /**
     * @param list<string>                $normalizedSources
     * @param array<string, list<string>> $normalizedBaselinesByTool
     */
    private function backfillCommit(
        HistoryEntry $entry,
        GitNotesStorage $storage,
        string $repositoryRoot,
        bool $runCoverage,
        string $coverageCommand,
        string $clover,
        bool $runAst,
        array $normalizedSources,
        bool $runDebt,
        array $normalizedBaselinesByTool,
        string $ref,
        OutputInterface $output,
    ): bool {
        if (!$runCoverage && !$runAst) {
            return $this->backfillDebtOnlyCommit($entry, $storage, $normalizedBaselinesByTool, $ref, $output);
        }

        try {
            $snapshot = $this->worktreeRunner->collectCommitSnapshot(
                $entry,
                $storage,
                $repositoryRoot,
                $runCoverage,
                $coverageCommand,
                $clover,
                $runAst,
                $normalizedSources,
                $runDebt ? fn (): ?DebtSummary => $this->collectDebtFromGit($storage, $entry->commitSha, $normalizedBaselinesByTool) : null,
                $output,
            );

            if ($snapshot === null) {
                return false;
            }

            $storage->recordNote($snapshot, $entry->commitSha, $ref);
            $this->writeRecordedLine($output, $entry, $snapshot);

            return true;
        } catch (Throwable $e) {
            $output->writeln(sprintf('<comment>Skipping %s (%s): %s</comment>', $entry->shortSha, $entry->subject, $e->getMessage()));

            return false;
        }
    }

    /**
     * @param array<string, list<string>> $normalizedBaselinesByTool
     */
    private function backfillDebtOnlyCommit(
        HistoryEntry $entry,
        GitNotesStorage $storage,
        array $normalizedBaselinesByTool,
        string $ref,
        OutputInterface $output,
    ): bool {
        try {
            $debtSummary = $this->collectDebtFromGit($storage, $entry->commitSha, $normalizedBaselinesByTool);
            if ($debtSummary === null) {
                $output->writeln(sprintf(
                    '<comment>Skipping %s (%s): none of the specified baseline files exist at this commit.</comment>',
                    $entry->shortSha,
                    $entry->subject,
                ));

                return false;
            }

            $snapshot = new QualitySnapshot(debt: $debtSummary);
            $storage->recordNote($snapshot, $entry->commitSha, $ref);
            $this->writeRecordedLine($output, $entry, $snapshot);

            return true;
        } catch (Throwable $e) {
            $output->writeln(sprintf('<comment>Skipping %s (%s): %s</comment>', $entry->shortSha, $entry->subject, $e->getMessage()));

            return false;
        }
    }

    /**
     * @param array<string, list<string>> $normalizedBaselinesByTool
     */
    private function collectDebtFromGit(GitNotesStorage $storage, string $commitSha, array $normalizedBaselinesByTool): ?DebtSummary
    {
        $contentLoader = static fn (string $relativePath): ?string => $storage->readFileAtCommit($commitSha, $relativePath);

        return $this->baselineDebtCollector->collectFromLoader($normalizedBaselinesByTool, $contentLoader);
    }

    private function writeRecordedLine(OutputInterface $output, HistoryEntry $entry, QualitySnapshot $snapshot): void
    {
        $output->writeln(sprintf(
            '<info>Recorded quality note on</info> <comment>%s</comment> <info>(%s): %s.</info>',
            $entry->shortSha,
            $entry->subject,
            $snapshot->formatSummary(),
        ));
    }
}
