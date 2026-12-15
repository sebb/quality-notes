<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Command;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Sebb\QualityNotes\Git\GitNotesStorage;
use Sebb\QualityNotes\Git\GitNotesStorageFactoryInterface;
use Sebb\QualityNotes\Tests\Support\GitRepository;
use Sebb\QualityNotes\Tests\Support\TestContainerFactory;
use Symfony\Component\Console\Command\Command;

final class CliErrorStreamRegressionTest extends TestCase
{
    private GitRepository $git;

    protected function setUp(): void
    {
        $this->git = GitRepository::create('quality-notes-cli-stderr');
        $this->git->commitFile('README.md', "# Demo\n", 'Initial commit');
    }

    protected function tearDown(): void
    {
        $this->git->cleanup();
    }

    public function testRecordDryRunAndInvalidInputsEmitErrorsToStderrOnly(): void
    {
        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        $recordTester = TestContainerFactory::createCommandTester('record', $storage);

        // --dry-run with no metric inputs
        $noInputsExit = $recordTester->execute([
            '--workspace' => $this->git->repoDir,
            '--dry-run' => true,
        ], ['capture_stderr_separately' => true]);
        self::assertSame(Command::FAILURE, $noInputsExit);
        self::assertSame('', $recordTester->getDisplay());
        self::assertStringNotContainsString('<error>', $recordTester->getDisplay());
        self::assertStringContainsString('No metric inputs provided', $recordTester->getErrorOutput());

        // --dry-run with missing clover file
        $missingFileExit = $recordTester->execute([
            '--clover' => $this->git->repoDir . '/missing.xml',
            '--workspace' => $this->git->repoDir,
            '--dry-run' => true,
        ], ['capture_stderr_separately' => true]);
        self::assertSame(Command::FAILURE, $missingFileExit);
        self::assertSame('', $recordTester->getDisplay());
        self::assertStringNotContainsString('<error>', $recordTester->getDisplay());
        self::assertStringContainsString('does not exist', $recordTester->getErrorOutput());

        // --dry-run with invalid --clover-root (relative path)
        $clover = $this->git->repoDir . '/coverage.xml';
        file_put_contents($clover, '<coverage><project><metrics statements="1" coveredstatements="1"/></project></coverage>');
        $badCloverRootExit = $recordTester->execute([
            '--clover' => $clover,
            '--clover-root' => 'relative/root',
            '--workspace' => $this->git->repoDir,
            '--dry-run' => true,
        ], ['capture_stderr_separately' => true]);
        self::assertSame(Command::FAILURE, $badCloverRootExit);
        self::assertSame('', $recordTester->getDisplay());
        self::assertStringContainsString('must be an absolute path', $recordTester->getErrorOutput());
    }

    public function testHistoryErrorsEmitToStderrOnly(): void
    {
        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        $historyTester = TestContainerFactory::createCommandTester('history', $storage);

        // Invalid branch
        $invalidBranchExit = $historyTester->execute([
            '--branch' => 'does-not-exist',
            '--no-fetch' => true,
        ], ['capture_stderr_separately' => true]);
        self::assertSame(Command::FAILURE, $invalidBranchExit);
        self::assertSame('', $historyTester->getDisplay());
        self::assertStringNotContainsString('<error>', $historyTester->getDisplay());
        self::assertStringContainsString('Failed to read git log', $historyTester->getErrorOutput());

        // Conflicting range and --branch
        $conflictExit = $historyTester->execute([
            'range' => 'HEAD~1..HEAD',
            '--branch' => 'main',
            '--no-fetch' => true,
        ], ['capture_stderr_separately' => true]);
        self::assertSame(Command::FAILURE, $conflictExit);
        self::assertSame('', $historyTester->getDisplay());
        self::assertStringNotContainsString('<error>', $historyTester->getDisplay());
        self::assertStringContainsString('Cannot specify both a commit range argument and the --branch option.', $historyTester->getErrorOutput());
    }

    public function testBackfillErrorsAndBrokenRepoRootEmitToStderrOnly(): void
    {
        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        $backfillTester = TestContainerFactory::createCommandTester('backfill', $storage);

        // Invalid branch
        $invalidBranchExit = $backfillTester->execute([
            '--branch' => 'does-not-exist',
            '--no-fetch' => true,
        ], ['capture_stderr_separately' => true]);
        self::assertSame(Command::FAILURE, $invalidBranchExit);
        self::assertSame('', $backfillTester->getDisplay());
        self::assertStringNotContainsString('<error>', $backfillTester->getDisplay());
        self::assertStringContainsString('Failed to read git log', $backfillTester->getErrorOutput());

        // Conflicting range and --branch
        $conflictExit = $backfillTester->execute([
            'range' => 'HEAD~1..HEAD',
            '--branch' => 'main',
            '--no-fetch' => true,
        ], ['capture_stderr_separately' => true]);
        self::assertSame(Command::FAILURE, $conflictExit);
        self::assertSame('', $backfillTester->getDisplay());
        self::assertStringNotContainsString('<error>', $backfillTester->getDisplay());
        self::assertStringContainsString('Cannot specify both a commit range argument and the --branch option.', $backfillTester->getErrorOutput());

        // Broken repo root causing getRepositoryRoot() to throw RuntimeException
        $missingWorkdir = $this->git->rootDir . '/broken-workdir';
        $brokenFactory = new class($missingWorkdir) implements GitNotesStorageFactoryInterface {
            public function __construct(private string $workingDirectory)
            {
            }

            public function create(?string $workingDirectory = null): GitNotesStorage
            {
                return TestContainerFactory::createStorage($this->workingDirectory);
            }
        };
        $brokenRootTester = TestContainerFactory::createCommandTester('backfill', overrides: [
            GitNotesStorageFactoryInterface::class => $brokenFactory,
        ]);
        $brokenRootExit = $brokenRootTester->execute([
            '--no-fetch' => true,
        ], ['capture_stderr_separately' => true]);
        self::assertSame(Command::FAILURE, $brokenRootExit);
        self::assertSame('', $brokenRootTester->getDisplay());
        self::assertStringNotContainsString('<error>', $brokenRootTester->getDisplay());
        self::assertNotSame('', trim($brokenRootTester->getErrorOutput()));

        // Storage factory create() throwing RuntimeException
        $throwingFactory = new class implements GitNotesStorageFactoryInterface {
            public function create(?string $workingDirectory = null): GitNotesStorage
            {
                throw new RuntimeException('Storage initialization failed');
            }
        };
        $throwingFactoryTester = TestContainerFactory::createCommandTester('backfill', overrides: [
            GitNotesStorageFactoryInterface::class => $throwingFactory,
        ]);
        $throwingFactoryExit = $throwingFactoryTester->execute([
            '--no-fetch' => true,
        ], ['capture_stderr_separately' => true]);
        self::assertSame(Command::FAILURE, $throwingFactoryExit);
        self::assertSame('', $throwingFactoryTester->getDisplay());
        self::assertStringContainsString('Storage initialization failed', $throwingFactoryTester->getErrorOutput());
    }
}
