<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Command;

use Sebb\QualityNotes\Debt\DebtSummary;
use Sebb\QualityNotes\Git\GitNotesStorage;
use Sebb\QualityNotes\Git\HistoryEntry;
use Sebb\QualityNotes\Snapshot\QualitySnapshot;
use Sebb\QualityNotes\Snapshot\SnapshotAssembler;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Process;

final readonly class WorktreeRunner
{
    public function __construct(
        private SnapshotAssembler $snapshotAssembler,
    ) {
    }

    /**
     * @param list<string>              $normalizedSources
     * @param ?callable(): ?DebtSummary $collectDebt
     */
    public function collectCommitSnapshot(
        HistoryEntry $entry,
        GitNotesStorage $storage,
        string $repositoryRoot,
        bool $runCoverage,
        string $coverageCommand,
        string $clover,
        bool $runAst,
        array $normalizedSources,
        ?callable $collectDebt,
        OutputInterface $output,
    ): ?QualitySnapshot {
        $worktreeDir = sys_get_temp_dir() . '/quality-notes-worktree-' . bin2hex(random_bytes(6));

        try {
            $storage->addWorktree($worktreeDir, $entry->commitSha);

            $cloverPath = $runCoverage
                ? $this->generateWorktreeClover($repositoryRoot, $worktreeDir, $coverageCommand, $clover)
                : null;
            if ($runCoverage && $cloverPath === null) {
                $output->writeln(sprintf(
                    '<comment>Skipping %s (%s): test command failed or "%s" was not generated.</comment>',
                    $entry->shortSha,
                    $entry->subject,
                    $clover,
                ));

                return null;
            }

            $existingSources = $runAst ? $this->resolveWorktreeSources($normalizedSources, $worktreeDir) : [];
            $debtSummary = $collectDebt !== null ? $collectDebt() : null;

            if ($runAst && $existingSources === [] && !$runCoverage && $debtSummary === null) {
                $output->writeln(sprintf(
                    '<comment>Skipping %s (%s): none of the specified source paths exist at this commit.</comment>',
                    $entry->shortSha,
                    $entry->subject,
                ));

                return null;
            }

            $snapshot = ($cloverPath !== null || $existingSources !== [])
                ? $this->snapshotAssembler->collect($cloverPath, $existingSources, $worktreeDir)
                : new QualitySnapshot();

            return $debtSummary !== null
                ? $snapshot->merge(new QualitySnapshot(debt: $debtSummary))
                : $snapshot;
        } finally {
            $storage->removeWorktree($worktreeDir);
        }
    }

    private function generateWorktreeClover(
        string $repositoryRoot,
        string $worktreeDir,
        string $coverageCommand,
        string $clover,
    ): ?string {
        $this->prepareWorktreeVendor($repositoryRoot, $worktreeDir);

        $process = Process::fromShellCommandline($coverageCommand, $worktreeDir, null, null, null);
        $process->run();

        $cloverPath = $worktreeDir . '/' . ltrim($clover, '/');
        if (!$process->isSuccessful() || !is_file($cloverPath)) {
            return null;
        }

        return $cloverPath;
    }

    /**
     * @param list<string> $normalizedSources
     *
     * @return list<string>
     */
    private function resolveWorktreeSources(array $normalizedSources, string $worktreeDir): array
    {
        return array_values(array_filter(
            $normalizedSources,
            static fn (string $path): bool => file_exists($path === '.' ? $worktreeDir : $worktreeDir . '/' . $path),
        ));
    }

    private function prepareWorktreeVendor(string $repositoryRoot, string $worktreeDir): void
    {
        $vendorDir = $repositoryRoot . '/vendor';
        $worktreeVendor = $worktreeDir . '/vendor';

        if (!is_dir($worktreeVendor) && !is_link($worktreeVendor) && is_dir($vendorDir)) {
            (new Process(['cp', '-a', $vendorDir, $worktreeVendor]))->mustRun();
        }

        if (!is_file($worktreeDir . '/composer.json')) {
            return;
        }

        if (
            !is_dir($worktreeVendor)
            || $this->fileHash($worktreeDir . '/composer.json') !== $this->fileHash($repositoryRoot . '/composer.json')
            || $this->fileHash($worktreeDir . '/composer.lock') !== $this->fileHash($repositoryRoot . '/composer.lock')
        ) {
            $composerCommand = is_file($worktreeDir . '/composer.lock')
                ? ['composer', 'install', '--no-interaction', '--no-progress', '--no-scripts']
                : ['composer', 'dump-autoload', '--no-interaction', '--no-scripts'];

            (new Process($composerCommand, $worktreeDir))->mustRun();
        }
    }

    private function fileHash(string $path): ?string
    {
        return is_file($path) ? (md5_file($path) ?: null) : null;
    }
}
