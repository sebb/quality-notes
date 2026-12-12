<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Command;

use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PHPUnit\Framework\TestCase;
use Sebb\QualityNotes\Analysis\CognitiveComplexityCalculator;
use Sebb\QualityNotes\Analysis\CyclomaticComplexityCalculator;
use Sebb\QualityNotes\Analysis\SourceAnalyzer;
use Sebb\QualityNotes\Analysis\TypeCoverageCalculator;
use Sebb\QualityNotes\Command\WorktreeRunner;
use Sebb\QualityNotes\Coverage\CloverParser;
use Sebb\QualityNotes\Debt\BaselineDebtCollector;
use Sebb\QualityNotes\Debt\DebtSummary;
use Sebb\QualityNotes\Debt\DeptracBaselineParser;
use Sebb\QualityNotes\Debt\PhpStanBaselineParser;
use Sebb\QualityNotes\Debt\PsalmBaselineParser;
use Sebb\QualityNotes\Debt\ToolDebtSummary;
use Sebb\QualityNotes\Git\HistoryEntry;
use Sebb\QualityNotes\Snapshot\SnapshotAssembler;
use Sebb\QualityNotes\Tests\Support\GitRepository;
use Sebb\QualityNotes\Tests\Support\TestContainerFactory;
use Symfony\Component\Console\Output\BufferedOutput;

final class WorktreeRunnerTest extends TestCase
{
    private GitRepository $git;

    protected function setUp(): void
    {
        $this->git = GitRepository::create('quality-notes-worktree-runner');
    }

    protected function tearDown(): void
    {
        $this->git->cleanup();
    }

    public function testCollectCommitSnapshotSkipsBeforeDebtWhenCoverageFailsAndCleansUpWorktree(): void
    {
        $sha = $this->git->commitFile('README.md', "# Demo\n", 'Initial commit');
        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        $entry = new HistoryEntry($sha, substr($sha, 0, 7), 'Initial commit', '2026-01-01', null);

        $runner = $this->createRunner();
        $debtCalled = false;
        $output = new BufferedOutput();

        $snapshot = $runner->collectCommitSnapshot(
            $entry,
            $storage,
            $this->git->repoDir,
            runCoverage: true,
            coverageCommand: 'exit 1',
            clover: 'coverage.xml',
            runAst: false,
            normalizedSources: [],
            collectDebt: static function () use (&$debtCalled): DebtSummary {
                $debtCalled = true;

                return new DebtSummary(tools: ['phpstan' => new ToolDebtSummary(total: 1)]);
            },
            output: $output,
        );

        self::assertNull($snapshot);
        self::assertFalse($debtCalled);
        self::assertStringContainsString('test command failed or "coverage.xml" was not generated', $output->fetch());
        self::assertSame(1, substr_count($this->git->runGit(['worktree', 'list', '--porcelain']), 'worktree '));
    }

    public function testCollectCommitSnapshotSkipsWhenAstSourcesDoNotExistAtCommit(): void
    {
        $sha = $this->git->commitFile('README.md', "# Demo\n", 'No src yet');
        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        $entry = new HistoryEntry($sha, substr($sha, 0, 7), 'No src yet', '2026-01-01', null);

        $runner = $this->createRunner();
        $output = new BufferedOutput();

        $snapshot = $runner->collectCommitSnapshot(
            $entry,
            $storage,
            $this->git->repoDir,
            runCoverage: false,
            coverageCommand: 'true',
            clover: 'coverage.xml',
            runAst: true,
            normalizedSources: ['src'],
            collectDebt: static fn (): ?DebtSummary => null,
            output: $output,
        );

        self::assertNull($snapshot);
        self::assertStringContainsString('none of the specified source paths exist at this commit', $output->fetch());
    }

    public function testCollectCommitSnapshotCollectsCoverageAstAndMergesDebt(): void
    {
        $sha = $this->git->commitFile('src/Demo.php', "<?php\nfinal class Demo { public function f(int \$x): int { return \$x; } }\n", 'Add Demo');
        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        $entry = new HistoryEntry($sha, substr($sha, 0, 7), 'Add Demo', '2026-01-01', null);

        $covCmd = <<<'SH'
        cat <<XML > coverage.xml
        <?xml version="1.0" encoding="UTF-8"?>
        <coverage><project><metrics statements="10" coveredstatements="8"/></project></coverage>
        XML
        SH;

        $runner = $this->createRunner();
        $output = new BufferedOutput();
        $snapshot = $runner->collectCommitSnapshot(
            $entry,
            $storage,
            $this->git->repoDir,
            runCoverage: true,
            coverageCommand: $covCmd,
            clover: 'coverage.xml',
            runAst: true,
            normalizedSources: ['src'],
            collectDebt: static fn (): DebtSummary => new DebtSummary(tools: ['phpstan' => new ToolDebtSummary(total: 4)]),
            output: $output,
        );

        self::assertNotNull($snapshot);
        self::assertSame(80.0, $snapshot->coverage?->project->percentage);
        self::assertNotNull($snapshot->complexity);
        self::assertNotNull($snapshot->types);
        self::assertSame(4, $snapshot->debt?->total);
        self::assertSame('', $output->fetch());
    }

    private function createRunner(): WorktreeRunner
    {
        $nodeFinder = new NodeFinder();

        return new WorktreeRunner(new SnapshotAssembler(
            new CloverParser(),
            new SourceAnalyzer(
                new CyclomaticComplexityCalculator(),
                new CognitiveComplexityCalculator(),
                new TypeCoverageCalculator($nodeFinder),
                $nodeFinder,
                (new ParserFactory())->createForNewestSupportedVersion(),
            ),
            new BaselineDebtCollector([
                new PhpStanBaselineParser(),
                new PsalmBaselineParser(),
                new DeptracBaselineParser(),
            ]),
        ));
    }
}
