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
use Sebb\QualityNotes\Command\BackfillRunner;
use Sebb\QualityNotes\Command\NoteRecorder;
use Sebb\QualityNotes\Command\WorktreeRunner;
use Sebb\QualityNotes\Coverage\CloverParser;
use Sebb\QualityNotes\Coverage\CoverageSummary;
use Sebb\QualityNotes\Coverage\ItemMetrics;
use Sebb\QualityNotes\Debt\BaselineDebtCollector;
use Sebb\QualityNotes\Debt\DeptracBaselineParser;
use Sebb\QualityNotes\Debt\PhpStanBaselineParser;
use Sebb\QualityNotes\Debt\PsalmBaselineParser;
use Sebb\QualityNotes\Git\HistoryEntry;
use Sebb\QualityNotes\Snapshot\QualitySnapshot;
use Sebb\QualityNotes\Snapshot\SnapshotAssembler;
use Sebb\QualityNotes\Tests\Support\GitRepository;
use Sebb\QualityNotes\Tests\Support\TestContainerFactory;
use Symfony\Component\Console\Output\BufferedOutput;

final class BackfillRunnerTest extends TestCase
{
    private GitRepository $git;

    protected function setUp(): void
    {
        $this->git = GitRepository::create('quality-notes-backfill-runner', withRemote: true);
    }

    protected function tearDown(): void
    {
        $this->git->cleanup();
    }

    public function testRunWithEmptyTargetsReportsNoOpAndPushesOnlyWhenRequested(): void
    {
        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        $this->git->commitSnapshot(
            $storage,
            'README.md',
            'Initial',
            new QualitySnapshot(coverage: new CoverageSummary(new ItemMetrics(10, 8))),
            content: "# Demo\n",
        );
        $this->git->runGit(['push', '-u', 'origin', 'main']);

        $runner = $this->createRunner();

        $noPushOut = new BufferedOutput();
        $runner->run([], $storage, $this->git->repoDir, false, 'true', 'coverage.xml', false, [], false, [], 'quality', 'origin', false, $noPushOut);
        $text = $noPushOut->fetch();
        self::assertStringContainsString('All inspected commits already have quality notes.', $text);
        self::assertStringNotContainsString('Pushed refs/notes/', $text);

        // Push with empty targets still pushes existing notes
        $pushOut = new BufferedOutput();
        $runner->run([], $storage, $this->git->repoDir, false, 'true', 'coverage.xml', false, [], false, [], 'quality', 'origin', true, $pushOut);
        $pushText = $pushOut->fetch();
        self::assertStringContainsString('All inspected commits already have quality notes.', $pushText);
        self::assertStringContainsString('Pushed refs/notes/quality to origin.', $pushText);
    }

    public function testRunDebtOnlyIsolatesPerCommitErrorsAndContinues(): void
    {
        $sha1 = $this->git->commitFile('README.md', "# Demo\n", 'Commit 1 missing baseline');
        $sha2 = $this->git->commitFile('phpstan-baseline.neon', "parameters:\n\tignoreErrors: [\n", 'Commit 2 malformed neon');
        $sha3 = $this->git->commitFile('phpstan-baseline.neon', "parameters:\n    ignoreErrors:\n        - { message: '#a#', count: 3, path: src/Foo.php }\n", 'Commit 3 valid neon');
        $this->git->runGit(['push', '-u', 'origin', 'main']);

        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        $targets = [
            new HistoryEntry($sha1, substr($sha1, 0, 7), 'Commit 1 missing baseline', '2026-01-01', null),
            new HistoryEntry($sha2, substr($sha2, 0, 7), 'Commit 2 malformed neon', '2026-01-02', null),
            new HistoryEntry($sha3, substr($sha3, 0, 7), 'Commit 3 valid neon', '2026-01-03', null),
        ];

        $output = new BufferedOutput();
        $this->createRunner()->run(
            $targets,
            $storage,
            $this->git->repoDir,
            runCoverage: false,
            coverageCommand: 'true',
            clover: 'coverage.xml',
            runAst: false,
            normalizedSources: [],
            runDebt: true,
            normalizedBaselinesByTool: ['phpstan' => ['phpstan-baseline.neon']],
            ref: 'quality',
            remote: 'origin',
            push: true,
            output: $output,
        );

        $text = $output->fetch();
        self::assertStringContainsString('none of the specified baseline files exist at this commit', $text);
        self::assertStringContainsString('Invalid NEON', $text);
        self::assertStringContainsString('Recorded quality note on', $text);
        self::assertStringContainsString('debt 3 (phpstan: 3)', $text);
        self::assertStringContainsString('Pushed refs/notes/quality to origin.', $text);

        self::assertNull($storage->readNote($sha1));
        self::assertNull($storage->readNote($sha2));
        self::assertSame(3, $storage->readNote($sha3)?->debt?->total);
    }

    public function testRunWorktreeCommitsIsolatesPerCommitExceptionsAndContinues(): void
    {
        $validSha = $this->git->commitFile('src/Mixed.php', "<?php\nfinal class MixedDemo { public function f(mixed \$x): int { return 1; } }\n", 'Valid AST commit');

        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        $targets = [
            new HistoryEntry('deadbeefdeadbeefdeadbeefdeadbeefdeadbeef', 'deadbee', 'Nonexistent commit', '2026-01-01', null),
            new HistoryEntry($validSha, substr($validSha, 0, 7), 'Valid AST commit', '2026-01-02', null),
        ];

        $output = new BufferedOutput();
        $this->createRunner()->run(
            $targets,
            $storage,
            $this->git->repoDir,
            runCoverage: false,
            coverageCommand: 'true',
            clover: 'coverage.xml',
            runAst: true,
            normalizedSources: ['src'],
            runDebt: false,
            normalizedBaselinesByTool: [],
            ref: 'quality',
            remote: 'origin',
            push: false,
            output: $output,
        );

        $text = $output->fetch();
        self::assertStringContainsString('Skipping deadbee (Nonexistent commit): Failed to create worktree', $text);
        self::assertStringContainsString('Recorded quality note on', $text);
        self::assertStringContainsString('types 100.00% (2/2, 1 mixed)', $text);
        self::assertNotNull($storage->readNote($validSha)?->types);
    }

    private function createRunner(): BackfillRunner
    {
        $nodeFinder = new NodeFinder();
        $debtCollector = new BaselineDebtCollector([
            new PhpStanBaselineParser(),
            new PsalmBaselineParser(),
            new DeptracBaselineParser(),
        ]);

        return new BackfillRunner(
            new WorktreeRunner(new SnapshotAssembler(
                new CloverParser(),
                new SourceAnalyzer(
                    new CyclomaticComplexityCalculator(),
                    new CognitiveComplexityCalculator(),
                    new TypeCoverageCalculator($nodeFinder),
                    $nodeFinder,
                    (new ParserFactory())->createForNewestSupportedVersion(),
                ),
                $debtCollector,
            )),
            $debtCollector,
            new NoteRecorder(),
        );
    }
}
