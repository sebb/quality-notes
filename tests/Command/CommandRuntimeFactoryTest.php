<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Command;

use InvalidArgumentException;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PHPUnit\Framework\TestCase;
use Sebb\QualityNotes\Analysis\CognitiveComplexityCalculator;
use Sebb\QualityNotes\Analysis\CyclomaticComplexityCalculator;
use Sebb\QualityNotes\Analysis\SourceAnalyzer;
use Sebb\QualityNotes\Analysis\TypeCoverageCalculator;
use Sebb\QualityNotes\Command\CommandRuntimeFactory;
use Sebb\QualityNotes\Command\Input\BaselineInput;
use Sebb\QualityNotes\Command\Input\GitNotesInput;
use Sebb\QualityNotes\Command\Input\MetricSourceInput;
use Sebb\QualityNotes\Config\ProjectConfigLoader;
use Sebb\QualityNotes\Coverage\CloverParser;
use Sebb\QualityNotes\Debt\BaselineDebtCollector;
use Sebb\QualityNotes\Debt\DeptracBaselineParser;
use Sebb\QualityNotes\Debt\PhpStanBaselineParser;
use Sebb\QualityNotes\Debt\PsalmBaselineParser;
use Sebb\QualityNotes\Snapshot\SnapshotAssembler;
use Sebb\QualityNotes\Tests\Support\CloverXmlBuilder;
use Sebb\QualityNotes\Tests\Support\FixedGitNotesStorageFactory;
use Sebb\QualityNotes\Tests\Support\GitRepository;
use Sebb\QualityNotes\Tests\Support\TestContainerFactory;

final class CommandRuntimeFactoryTest extends TestCase
{
    private GitRepository $git;

    protected function setUp(): void
    {
        $this->git = GitRepository::create('quality-notes-runtime-factory');
        $this->git->commitFile('src/Foo.php', "<?php\nfinal class Foo {}\n", 'Initial commit');
    }

    protected function tearDown(): void
    {
        $this->git->cleanup();
    }

    public function testCreateForWorkspaceHistoryAndBackfillResolveConfigAndCliOverrides(): void
    {
        file_put_contents($this->git->repoDir . '/quality-notes.json', json_encode([
            'ref' => 'config-ref',
            'remote' => 'upstream',
            'clover' => 'cov.xml',
            'source' => ['src'],
        ], JSON_THROW_ON_ERROR));

        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        $factory = new CommandRuntimeFactory(
            new FixedGitNotesStorageFactory($storage),
            new ProjectConfigLoader(),
            $this->createSnapshotAssembler(),
        );

        // Workspace runtime uses config defaults and allows CLI override
        $wsRuntimeDefault = $factory->createForWorkspace(new GitNotesInput(), $this->git->repoDir);
        self::assertSame($this->git->repoDir, $wsRuntimeDefault->workspace);
        self::assertNull($wsRuntimeDefault->repositoryRoot);
        self::assertSame('config-ref', $wsRuntimeDefault->ref);
        self::assertSame('upstream', $wsRuntimeDefault->remote);

        $wsRuntimeOverride = $factory->createForWorkspace(new GitNotesInput(ref: 'cli-ref', remote: 'fork'), $this->git->repoDir);
        self::assertSame('cli-ref', $wsRuntimeOverride->ref);
        self::assertSame('fork', $wsRuntimeOverride->remote);

        // History runtime leaves workspace null and loads config for storage
        $historyRuntime = $factory->createForHistory(new GitNotesInput());
        self::assertNull($historyRuntime->workspace);
        self::assertNull($historyRuntime->repositoryRoot);
        self::assertSame('config-ref', $historyRuntime->ref);
        self::assertSame('upstream', $historyRuntime->remote);

        // Backfill runtime resolves repositoryRoot and loads config from repositoryRoot
        $backfillRuntime = $factory->createForBackfill(new GitNotesInput());
        self::assertNull($backfillRuntime->workspace);
        self::assertSame(realpath($this->git->repoDir), $backfillRuntime->repositoryRoot);
        self::assertSame('config-ref', $backfillRuntime->ref);
        self::assertSame('upstream', $backfillRuntime->remote);
    }

    public function testCollectSnapshotInvokesBeforeCollectBeforeAssembling(): void
    {
        file_put_contents($this->git->repoDir . '/cov.xml', CloverXmlBuilder::simple($this->git->repoDir, 10, 8));
        file_put_contents($this->git->repoDir . '/quality-notes.json', json_encode([
            'clover' => 'cov.xml',
            'source' => ['src'],
        ], JSON_THROW_ON_ERROR));

        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        $factory = new CommandRuntimeFactory(
            new FixedGitNotesStorageFactory($storage),
            new ProjectConfigLoader(),
            $this->createSnapshotAssembler(),
        );

        $runtime = $factory->createForWorkspace(new GitNotesInput(), $this->git->repoDir);

        $callbackArgs = null;
        $snapshot = $factory->collectSnapshot(
            $runtime,
            new MetricSourceInput(),
            new BaselineInput(),
            static function (bool $hasClover, bool $hasSource, bool $hasDebt) use (&$callbackArgs): void {
                $callbackArgs = [$hasClover, $hasSource, $hasDebt];
            },
        );

        self::assertSame([true, true, false], $callbackArgs);
        self::assertNotNull($snapshot->coverage);
        self::assertSame(80.0, $snapshot->coverage->project->percentage);
        self::assertNotNull($snapshot->complexity);

        // Throwing inside $beforeCollect aborts before reading missing clover file
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('gate pre-check failed');
        $factory->collectSnapshot(
            $runtime,
            new MetricSourceInput(clover: $this->git->repoDir . '/missing.xml'),
            new BaselineInput(),
            static function (): void {
                throw new InvalidArgumentException('gate pre-check failed');
            },
        );
    }

    private function createSnapshotAssembler(): SnapshotAssembler
    {
        $nodeFinder = new NodeFinder();

        return new SnapshotAssembler(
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
        );
    }
}
