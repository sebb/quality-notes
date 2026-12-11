<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Command;

use InvalidArgumentException;
use Sebb\QualityNotes\Config\ProjectConfigLoader;
use Sebb\QualityNotes\Debt\DebtSummary;
use Sebb\QualityNotes\Debt\PhpStanBaselineParser;
use Sebb\QualityNotes\Debt\PsalmBaselineParser;
use Sebb\QualityNotes\Debt\ToolDebtSummary;
use Sebb\QualityNotes\Git\GitNotesStorage;
use Sebb\QualityNotes\Git\GitNotesStorageFactoryInterface;
use Sebb\QualityNotes\Git\HistoryEntry;
use Sebb\QualityNotes\Snapshot\MetricSection;
use Sebb\QualityNotes\Snapshot\QualitySnapshot;
use Sebb\QualityNotes\Snapshot\SnapshotAssembler;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Process;
use Throwable;

#[AsCommand(
    name: 'backfill',
    description: 'Backfill missing quality notes on recent commits or a commit range using a temporary Git worktree.',
)]
final readonly class BackfillCommand
{
    private const string DEFAULT_COVERAGE_COMMAND = 'XDEBUG_MODE=coverage vendor/bin/phpunit --coverage-clover=coverage.xml';

    public function __construct(
        private SnapshotAssembler $snapshotAssembler,
        private GitNotesStorageFactoryInterface $storageFactory,
        private ProjectConfigLoader $configLoader,
        private PhpStanBaselineParser $phpStanBaselineParser,
        private PsalmBaselineParser $psalmBaselineParser,
    ) {
    }

    /**
     * @param list<string> $source
     * @param list<string> $phpstanBaseline
     * @param list<string> $psalmBaseline
     */
    public function __invoke(
        OutputInterface $output,
        #[Argument(description: 'Git commit reference or double-/triple-dot range to inspect (e.g. "v0.1.0..v0.2.0", "main..HEAD", "main...feature")')]
        ?string $range = null,
        #[Option(description: 'Maximum number of commits to inspect (defaults to 10 unless a double-/triple-dot range is given)', shortcut: 'l')]
        ?int $limit = null,
        #[Option(description: 'Branch or commit reference to inspect (defaults to "HEAD"; cannot be combined with the range argument)', shortcut: 'b')]
        ?string $branch = null,
        #[Option(description: 'PHP source file or directory to analyze for complexity and type coverage without running tests (repeatable)')]
        array $source = [],
        #[Option(description: 'Path to a PHPStan baseline NEON file to track baseline debt without running tests (repeatable)')]
        array $phpstanBaseline = [],
        #[Option(description: 'Path to a Psalm baseline XML file to track baseline debt without running tests (repeatable)')]
        array $psalmBaseline = [],
        #[Option(description: 'Shell command to generate the Clover XML file in the worktree (defaults to PHPUnit when --source is not used)', shortcut: 'c')]
        ?string $command = null,
        #[Option(description: 'Relative path to the Clover XML file generated inside the worktree (default: "coverage.xml")')]
        ?string $clover = null,
        #[Option(description: 'Recompute and overwrite commits that already have the requested quality sections', shortcut: 'f')]
        bool $force = false,
        #[Option(description: 'Path to a quality-notes JSON configuration file')]
        ?string $config = null,
        #[Option(description: 'Git notes ref namespace (e.g. "quality" for refs/notes/quality, default: "quality")')]
        ?string $ref = null,
        #[Option(description: 'Git remote name for fetching and pushing notes (default: "origin")')]
        ?string $remote = null,
        #[Option(description: 'Fetch quality notes from the remote before backfilling')]
        bool $fetch = true,
        #[Option(description: 'Push the updated quality notes ref to the remote repository after backfilling', shortcut: 'p')]
        bool $push = false,
    ): int {
        $storage = $this->storageFactory->create();
        $repositoryRoot = $storage->getRepositoryRoot();

        try {
            $projectConfig = $this->configLoader->load($config, $repositoryRoot);
            $effectiveSource = $projectConfig->resolveSource($source);
            $effectivePhpStanBaselines = $projectConfig->resolvePhpStanBaselines($phpstanBaseline);
            $effectivePsalmBaselines = $projectConfig->resolvePsalmBaselines($psalmBaseline);
            $effectiveClover = $projectConfig->resolveBackfillClover($clover);
            $effectiveRef = $projectConfig->resolveRef($ref);
            $effectiveRemote = $projectConfig->resolveRemote($remote);
            $normalizedBaselinesByTool = $this->normalizeBaselinesByTool($effectivePhpStanBaselines, $effectivePsalmBaselines, $repositoryRoot);
            $runAst = $effectiveSource !== [];
            $runDebt = $normalizedBaselinesByTool !== [];
            $runCoverage = (!$runAst && !$runDebt) || $command !== null;
            $coverageCommand = $command ?? self::DEFAULT_COVERAGE_COMMAND;

            $target = HistoryTarget::resolve($range, $branch, $limit);
            $normalizedSources = $runAst ? $this->normalizeSourcePaths($effectiveSource, $repositoryRoot) : [];

            if ($fetch) {
                $storage->fetchNotes($effectiveRef, $effectiveRemote);
            }

            $entries = $storage->getHistory($target->limit, $target->revisionRange, $effectiveRef, !$force);
        } catch (Throwable $e) {
            $output->writeln(sprintf('<error>%s</error>', $e->getMessage()));

            return Command::FAILURE;
        }

        if ($entries === []) {
            $output->writeln('<comment>No commits found.</comment>');

            return Command::SUCCESS;
        }

        $targets = $this->selectTargets($entries, $force, $runCoverage, $runAst, array_keys($normalizedBaselinesByTool));
        $recordedCount = $this->processTargets(
            $targets,
            $storage,
            $repositoryRoot,
            $runCoverage,
            $coverageCommand,
            $effectiveClover,
            $runAst,
            $normalizedSources,
            $runDebt,
            $normalizedBaselinesByTool,
            $effectiveRef,
            $output,
        );

        if ($push && ($recordedCount > 0 || $targets === [])) {
            return $this->pushBackfilledNotes($storage, $effectiveRef, $effectiveRemote, $output);
        }

        return Command::SUCCESS;
    }

    /**
     * @param list<HistoryEntry>          $targets
     * @param list<string>                $normalizedSources
     * @param array<string, list<string>> $normalizedBaselinesByTool
     */
    private function processTargets(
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
        OutputInterface $output,
    ): int {
        if ($targets === []) {
            $output->writeln('<info>All inspected commits already have quality notes.</info>');

            return 0;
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

        return $recordedCount;
    }

    private function pushBackfilledNotes(GitNotesStorage $storage, string $ref, string $remote, OutputInterface $output): int
    {
        try {
            $storage->pushNotes($ref, $remote);
            $output->writeln(sprintf('<info>Pushed refs/notes/%s to %s.</info>', ltrim($ref, '/'), $remote));

            return Command::SUCCESS;
        } catch (Throwable $e) {
            $output->writeln(sprintf('<error>%s</error>', $e->getMessage()));

            return Command::FAILURE;
        }
    }

    /**
     * @param list<HistoryEntry> $entries
     * @param list<string>       $requestedDebtTools
     *
     * @return list<HistoryEntry>
     */
    private function selectTargets(array $entries, bool $force, bool $runCoverage, bool $runAst, array $requestedDebtTools): array
    {
        return array_reverse(array_values(array_filter(
            $entries,
            fn (HistoryEntry $entry): bool => $this->needsBackfill($entry, $force, $runCoverage, $runAst, $requestedDebtTools),
        )));
    }

    /**
     * @param list<string> $requestedDebtTools
     */
    private function needsBackfill(HistoryEntry $entry, bool $force, bool $runCoverage, bool $runAst, array $requestedDebtTools): bool
    {
        if ($force || $entry->snapshot === null) {
            return true;
        }

        if ($runCoverage && !$entry->snapshot->hasSection(MetricSection::Coverage)) {
            return true;
        }

        if ($runAst && (!$entry->snapshot->hasSection(MetricSection::Complexity) || !$entry->snapshot->hasSection(MetricSection::Types))) {
            return true;
        }

        return array_any(
            $requestedDebtTools,
            static fn (string $toolSlug): bool => !isset($entry->snapshot->debt?->tools[$toolSlug]),
        );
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

        $worktreeDir = sys_get_temp_dir() . '/quality-notes-worktree-' . bin2hex(random_bytes(6));

        try {
            $storage->addWorktree($worktreeDir, $entry->commitSha);

            $snapshot = $this->collectWorktreeSnapshot(
                $entry,
                $storage,
                $repositoryRoot,
                $worktreeDir,
                $runCoverage,
                $coverageCommand,
                $clover,
                $runAst,
                $normalizedSources,
                $runDebt,
                $normalizedBaselinesByTool,
                $output,
            );

            if ($snapshot === null) {
                return false;
            }

            $storage->recordNote($snapshot, $entry->commitSha, $ref);

            $output->writeln(sprintf(
                '<info>Recorded quality note on</info> <comment>%s</comment> <info>(%s): %s.</info>',
                $entry->shortSha,
                $entry->subject,
                $this->formatRecordedSummary($snapshot),
            ));

            return true;
        } catch (Throwable $e) {
            $output->writeln(sprintf('<comment>Skipping %s (%s): %s</comment>', $entry->shortSha, $entry->subject, $e->getMessage()));

            return false;
        } finally {
            $storage->removeWorktree($worktreeDir);
        }
    }

    /**
     * @param list<string>                $normalizedSources
     * @param array<string, list<string>> $normalizedBaselinesByTool
     */
    private function collectWorktreeSnapshot(
        HistoryEntry $entry,
        GitNotesStorage $storage,
        string $repositoryRoot,
        string $worktreeDir,
        bool $runCoverage,
        string $coverageCommand,
        string $clover,
        bool $runAst,
        array $normalizedSources,
        bool $runDebt,
        array $normalizedBaselinesByTool,
        OutputInterface $output,
    ): ?QualitySnapshot {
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
        $debtSummary = $runDebt ? $this->collectDebtFromGit($storage, $entry->commitSha, $normalizedBaselinesByTool) : null;

        if ($this->shouldSkipMissingSourcesCommit($runAst, $runCoverage, $existingSources, $debtSummary)) {
            $output->writeln(sprintf(
                '<comment>Skipping %s (%s): none of the specified source paths exist at this commit.</comment>',
                $entry->shortSha,
                $entry->subject,
            ));

            return null;
        }

        return $this->buildWorktreeSnapshot($cloverPath, $existingSources, $worktreeDir, $debtSummary);
    }

    /**
     * @param list<string> $existingSources
     */
    private function shouldSkipMissingSourcesCommit(
        bool $runAst,
        bool $runCoverage,
        array $existingSources,
        ?DebtSummary $debtSummary,
    ): bool {
        return $runAst && $existingSources === [] && !$runCoverage && $debtSummary === null;
    }

    /**
     * @param list<string> $existingSources
     */
    private function buildWorktreeSnapshot(
        ?string $cloverPath,
        array $existingSources,
        string $worktreeDir,
        ?DebtSummary $debtSummary,
    ): QualitySnapshot {
        $snapshot = ($cloverPath !== null || $existingSources !== [])
            ? $this->snapshotAssembler->collect($cloverPath, $existingSources, $worktreeDir)
            : new QualitySnapshot();

        return $debtSummary !== null
            ? $snapshot->merge(new QualitySnapshot(debt: $debtSummary))
            : $snapshot;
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

            $output->writeln(sprintf(
                '<info>Recorded quality note on</info> <comment>%s</comment> <info>(%s): %s.</info>',
                $entry->shortSha,
                $entry->subject,
                $this->formatRecordedSummary($snapshot),
            ));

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
        $tools = [];
        foreach ($normalizedBaselinesByTool as $toolSlug => $baselinePaths) {
            $toolSummary = $this->collectToolDebtFromGit($toolSlug, $baselinePaths, $storage, $commitSha);
            if ($toolSummary !== null) {
                $tools[$toolSlug] = $toolSummary;
            }
        }

        if ($tools === []) {
            return null;
        }

        ksort($tools);

        return new DebtSummary(tools: $tools);
    }

    /**
     * @param list<string> $baselinePaths
     */
    private function collectToolDebtFromGit(
        string $toolSlug,
        array $baselinePaths,
        GitNotesStorage $storage,
        string $commitSha,
    ): ?ToolDebtSummary {
        $combined = null;
        $includeLoader = static fn (string $relativePath): ?string => $storage->readFileAtCommit($commitSha, $relativePath);

        foreach ($baselinePaths as $baselinePath) {
            $content = $storage->readFileAtCommit($commitSha, $baselinePath);
            if ($content === null) {
                continue;
            }

            $parsed = $toolSlug === $this->phpStanBaselineParser->toolSlug()
                ? $this->phpStanBaselineParser->parseContent($content, $baselinePath, $includeLoader)
                : $this->psalmBaselineParser->parseContent($content, $baselinePath);
            $combined = $combined === null ? $parsed : $combined->add($parsed);
        }

        return $combined;
    }

    /**
     * @param list<string> $phpStanBaselines
     * @param list<string> $psalmBaselines
     *
     * @return array<string, list<string>>
     */
    private function normalizeBaselinesByTool(array $phpStanBaselines, array $psalmBaselines, string $repositoryRoot): array
    {
        $byTool = [];

        if ($phpStanBaselines !== []) {
            $byTool[$this->phpStanBaselineParser->toolSlug()] = $this->normalizeSourcePaths($phpStanBaselines, $repositoryRoot);
        }

        if ($psalmBaselines !== []) {
            $byTool[$this->psalmBaselineParser->toolSlug()] = $this->normalizeSourcePaths($psalmBaselines, $repositoryRoot);
        }

        return $byTool;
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

    private function formatRecordedSummary(QualitySnapshot $snapshot): string
    {
        $details = [];

        if ($snapshot->coverage !== null) {
            $project = $snapshot->coverage->project;
            $details[] = sprintf('%.2f%% (%d/%d statements)', $project->percentage, $project->covered, $project->statements);
        }

        if ($snapshot->complexity !== null && $snapshot->types !== null) {
            $mixedSuffix = ($snapshot->types->project->mixed ?? 0) > 0
                ? sprintf(' (%d mixed)', $snapshot->types->project->mixed)
                : '';

            $details[] = sprintf(
                'cognitive max %d / avg %.2f, types %.2f%%%s',
                $snapshot->complexity->project->cognitive->max,
                $snapshot->complexity->project->cognitive->avg,
                $snapshot->types->project->percentage,
                $mixedSuffix,
            );
        }

        if ($snapshot->debt !== null) {
            $details[] = sprintf('debt %d', $snapshot->debt->total);
        }

        return implode('; ', $details);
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

    /**
     * @param list<string> $source
     *
     * @return list<string>
     */
    private function normalizeSourcePaths(array $source, string $repositoryRoot): array
    {
        $roots = $this->resolveRepositoryRoots($repositoryRoot);

        return array_map(
            fn (string $rawPath): string => $this->normalizeSingleSourcePath($rawPath, $roots),
            $source,
        );
    }

    /**
     * @return list<string>
     */
    private function resolveRepositoryRoots(string $repositoryRoot): array
    {
        $normalizedRoot = rtrim(str_replace('\\', '/', $repositoryRoot), '/');
        $realRoot = realpath($normalizedRoot);
        $normalizedRealRoot = $realRoot !== false ? rtrim(str_replace('\\', '/', $realRoot), '/') : null;

        return array_values(array_unique(array_filter(
            [$normalizedRoot, $normalizedRealRoot],
            static fn (?string $root): bool => $root !== null && $root !== '',
        )));
    }

    /**
     * @param list<string> $roots
     */
    private function normalizeSingleSourcePath(string $rawPath, array $roots): string
    {
        $candidate = str_replace('\\', '/', $rawPath);
        $isAbsolute = str_starts_with($candidate, '/') || preg_match('/^[A-Za-z]:\//', $candidate) === 1;
        $relative = $isAbsolute ? $this->stripRepositoryRoot($candidate, $rawPath, $roots) : $candidate;

        if (preg_match('#(^|/)\.\.(/|$)#', $relative) === 1) {
            throw new InvalidArgumentException(sprintf('Source path "%s" cannot traverse outside the repository root.', $rawPath));
        }

        $cleaned = trim((string) preg_replace('#^(\./)+#', '', $relative), '/');

        return $cleaned === '' ? '.' : $cleaned;
    }

    /**
     * @param list<string> $roots
     */
    private function stripRepositoryRoot(string $candidate, string $rawPath, array $roots): string
    {
        $resolved = realpath($candidate);
        $checkPath = $resolved !== false ? str_replace('\\', '/', $resolved) : rtrim($candidate, '/');

        foreach ($roots as $root) {
            if ($checkPath === $root) {
                return '.';
            }

            if (str_starts_with($checkPath, $root . '/')) {
                return substr($checkPath, strlen($root) + 1);
            }
        }

        throw new InvalidArgumentException(sprintf('Source path "%s" must be inside the repository root.', $rawPath));
    }
}
