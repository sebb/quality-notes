<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Command;

use PHPUnit\Framework\TestCase;
use Sebb\QualityNotes\Coverage\CoverageSummary;
use Sebb\QualityNotes\Coverage\ItemMetrics;
use Sebb\QualityNotes\Git\BaselineResolutionStrategy;
use Sebb\QualityNotes\Snapshot\MetricSection;
use Sebb\QualityNotes\Snapshot\QualitySnapshot;
use Sebb\QualityNotes\Tests\Support\CloverXmlBuilder;
use Sebb\QualityNotes\Tests\Support\GitRepository;
use Sebb\QualityNotes\Tests\Support\TestContainerFactory;
use Symfony\Component\Console\Command\Command;

final class RecordCommandTest extends TestCase
{
    private GitRepository $git;

    protected function setUp(): void
    {
        $this->git = GitRepository::create('quality-notes-record-command', withRemote: true);
    }

    protected function tearDown(): void
    {
        $this->git->cleanup();
    }

    public function testRecordAndPushAcrossCommitsAndBranches(): void
    {
        $commit1Sha = $this->git->commitFile('file.txt', "commit 1\n", 'Initial commit on main');
        $this->git->runGit(['push', '-u', 'origin', 'main']);

        $clover1 = $this->git->repoDir . '/coverage-1.xml';
        file_put_contents($clover1, CloverXmlBuilder::simple(
            $this->git->repoDir,
            100,
            80,
            'src/Service/DemoService.php',
            'App\\Service\\DemoService',
            'App\\Service',
        ));

        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        $recordTester = TestContainerFactory::createCommandTester('record', $storage);
        $exitCode = $recordTester->execute([
            '--clover' => $clover1,
            '--workspace' => $this->git->repoDir,
            '--push' => true,
        ]);
        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertStringContainsString('Pushed refs/notes/quality to origin.', $recordTester->getDisplay());

        $commit2Sha = $this->git->commitFile('file.txt', "commit 2\n", 'Second commit on main');
        $this->git->runGit(['push', 'origin', 'main']);

        $clover2 = $this->git->repoDir . '/coverage-2.xml';
        file_put_contents($clover2, CloverXmlBuilder::simple(
            $this->git->repoDir,
            100,
            82,
            'src/Service/DemoService.php',
            'App\\Service\\DemoService',
            'App\\Service',
        ));

        $exitCode2 = $recordTester->execute([
            '--clover' => $clover2,
            '--workspace' => $this->git->repoDir,
            '--push' => true,
        ]);
        self::assertSame(Command::SUCCESS, $exitCode2);

        // Commit 3 without a note
        $this->git->commitFile('file.txt', "commit 3\n", 'Docs commit without coverage note');
        $this->git->runGit(['push', 'origin', 'main']);

        // Feature branch + delete local notes ref to verify remote push persisted
        $this->git->runGit(['checkout', '-b', 'feature/improve-tests']);
        $this->git->commitFile('file.txt', "feature commit\n", 'Add feature tests');
        $this->git->runGit(['update-ref', '-d', 'refs/notes/quality']);

        $storage->fetchNotes();
        self::assertNull($storage->resolveBaseline('origin/main', BaselineResolutionStrategy::MergeBase, maxWalkBack: 0));

        $resolved = $storage->resolveBaseline(
            'origin/main',
            BaselineResolutionStrategy::MergeBase,
            requiredSection: MetricSection::Coverage,
        );
        self::assertNotNull($resolved);
        self::assertSame($commit2Sha, $resolved->commitSha);
        self::assertSame(1, $resolved->commitsBehindTarget);
        self::assertNotNull($resolved->snapshot->coverage);
        self::assertSame(82.0, $resolved->snapshot->coverage->project->percentage);

        $resolvedDirect = $storage->resolveBaseline($commit1Sha, BaselineResolutionStrategy::Direct);
        self::assertNotNull($resolvedDirect);
        self::assertSame($commit1Sha, $resolvedDirect->commitSha);
        self::assertSame(0, $resolvedDirect->commitsBehindTarget);
        self::assertNotNull($resolvedDirect->snapshot->coverage);
        self::assertSame(80.0, $resolvedDirect->snapshot->coverage->project->percentage);
    }

    public function testRecordErrorPathsMergeAndDryRun(): void
    {
        $this->git->commitFile('file.txt', "init\n", 'Init');

        $clover = $this->git->repoDir . '/coverage.xml';
        file_put_contents($clover, CloverXmlBuilder::simple(
            $this->git->repoDir,
            50,
            40,
            'src/Service/DemoService.php',
            'App\\Service\\DemoService',
            'App\\Service',
        ));

        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        $recordTester = TestContainerFactory::createCommandTester('record', $storage);

        // Missing collector option fails clearly
        $noCollectorRecordExit = $recordTester->execute([
            '--workspace' => $this->git->repoDir,
        ]);
        self::assertSame(Command::FAILURE, $noCollectorRecordExit);
        self::assertStringContainsString('No metric inputs provided', $recordTester->getDisplay());

        // Dry run outputs JSON without touching git notes or emitting "empty"
        $dryExit = $recordTester->execute([
            '--clover' => $clover,
            '--workspace' => $this->git->repoDir,
            '--dry-run' => true,
        ]);
        self::assertSame(Command::SUCCESS, $dryExit);
        self::assertStringContainsString('"percentage": 80.0', $recordTester->getDisplay());
        self::assertStringNotContainsString('"empty"', $recordTester->getDisplay());
        self::assertNull($storage->readNote('HEAD'));

        // Recording coverage onto a commit with an existing unknown section preserves that section
        $this->git->runGit(['notes', '--ref=quality', 'add', '-f', '-m', '{"version":1,"duplication":{"percentage":3.5,"items":{}}}', 'HEAD']);
        $mergeExit = $recordTester->execute([
            '--clover' => $clover,
            '--workspace' => $this->git->repoDir,
            '--no-fetch' => true,
        ]);
        self::assertSame(Command::SUCCESS, $mergeExit);
        $rawMergedNote = $this->git->runGit(['notes', '--ref=quality', 'show', 'HEAD']);
        self::assertStringContainsString('"items": {}', $rawMergedNote);
        $decodedMergedNote = json_decode($rawMergedNote, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decodedMergedNote);
        self::assertSame(['version', 'coverage', 'duplication'], array_keys($decodedMergedNote));

        // Recording onto a commit with an unsupported newer schema version fails cleanly without overwriting
        $v2Json = '{"version":2,"complexity":{"max":9}}';
        $this->git->runGit(['notes', '--ref=quality', 'add', '-f', '-m', $v2Json, 'HEAD']);
        $v2RecordExit = $recordTester->execute([
            '--clover' => $clover,
            '--workspace' => $this->git->repoDir,
            '--no-fetch' => true,
        ]);
        self::assertSame(Command::FAILURE, $v2RecordExit);
        self::assertStringContainsString('unsupported schema version', $recordTester->getDisplay());
        self::assertSame($v2Json, $this->git->runGit(['notes', '--ref=quality', 'show', 'HEAD']));
        $this->git->runGit(['notes', '--ref=quality', 'remove', 'HEAD']);

        // Missing clover file fails cleanly
        $missingRecordExit = $recordTester->execute([
            '--clover' => $this->git->repoDir . '/missing.xml',
            '--workspace' => $this->git->repoDir,
        ]);
        self::assertSame(Command::FAILURE, $missingRecordExit);

        // Invalid commit reference fails cleanly
        $badCommitExit = $recordTester->execute([
            '--clover' => $clover,
            '--commit' => 'nonexistent-ref',
            '--workspace' => $this->git->repoDir,
            '--no-fetch' => true,
        ]);
        self::assertSame(Command::FAILURE, $badCommitExit);
        self::assertStringContainsString('Could not resolve Git reference', $recordTester->getDisplay());
    }

    public function testAbortsWhenFetchNotesFails(): void
    {
        $this->git->commitFile('app.txt', "init\n", 'Init');

        $clover = $this->git->repoDir . '/coverage.xml';
        file_put_contents($clover, CloverXmlBuilder::simple($this->git->repoDir, 10, 8));

        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        $recordTester = TestContainerFactory::createCommandTester('record', $storage);
        $recordExit = $recordTester->execute([
            '--clover' => $clover,
            '--workspace' => $this->git->repoDir,
            '--remote' => 'nonexistent-remote',
        ]);
        self::assertSame(Command::FAILURE, $recordExit);
        self::assertStringContainsString('Failed to synchronize quality notes from remote "nonexistent-remote".', $recordTester->getDisplay());
    }

    public function testRecordOverwritesLegacyFlatNotes(): void
    {
        $commitSha = $this->git->commitFile('app.txt', "legacy\n", 'Commit legacy note');
        $legacyJson = '{"project":{"statements":100,"covered":80,"percentage":80.0},"items":{},"version":1}';
        $this->git->runGit(['notes', '--ref=quality', 'add', '-f', '-m', $legacyJson, $commitSha]);

        $cloverCurrent = $this->git->repoDir . '/coverage-current.xml';
        file_put_contents($cloverCurrent, CloverXmlBuilder::simple($this->git->repoDir, 100, 85));

        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        $recordTester = TestContainerFactory::createCommandTester('record', $storage);
        $recordExit = $recordTester->execute([
            '--clover' => $cloverCurrent,
            '--workspace' => $this->git->repoDir,
            '--no-fetch' => true,
        ]);
        self::assertSame(Command::SUCCESS, $recordExit);

        $recorded = TestContainerFactory::createStorage($this->git->repoDir)->readNote($commitSha);
        self::assertNotNull($recorded?->coverage);
        self::assertSame(85.0, $recorded->coverage->project->percentage);
    }

    public function testRecordWithSourceAnalysisAndCrap(): void
    {
        $this->git->commitFile('src/Worker.php', <<<'PHP'
        <?php

        namespace App;

        final class Worker
        {
            public function run(int $value): int
            {
                return $value + 1;
            }
        }
        PHP, 'Baseline Worker');
        $this->git->runGit(['push', '-u', 'origin', 'main']);

        $cloverBase = $this->git->repoDir . '/clover-base.xml';
        file_put_contents($cloverBase, CloverXmlBuilder::withCrap($this->git->repoDir, 100, 80, 12.0));

        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        $recordTester = TestContainerFactory::createCommandTester('record', $storage);
        $baseRecordExit = $recordTester->execute([
            '--clover' => $cloverBase,
            '--source' => ['src'],
            '--workspace' => $this->git->repoDir,
            '--push' => true,
        ]);
        self::assertSame(Command::SUCCESS, $baseRecordExit);
        self::assertStringContainsString('cognitive max 0', $recordTester->getDisplay());

        // Source-only record works without --clover on a new commit
        $this->git->commitFile('src/Worker.php', <<<'PHP'
        <?php

        namespace App;

        final class Worker
        {
            public function run($value)
            {
                if ($value !== null) {
                    if ($value > 0) {
                        if ($value < 10) {
                            return $value;
                        }
                    }
                }

                return 0;
            }
        }
        PHP, 'Regress Worker');

        $sourceOnlyExit = $recordTester->execute([
            '--source' => ['src'],
            '--workspace' => $this->git->repoDir,
            '--no-fetch' => true,
        ]);
        self::assertSame(Command::SUCCESS, $sourceOnlyExit);
        $featNote = TestContainerFactory::createStorage($this->git->repoDir)->readNote('HEAD');
        self::assertNotNull($featNote);
        self::assertNull($featNote->coverage);
        self::assertNotNull($featNote->complexity);
        self::assertNotNull($featNote->types);
    }

    public function testRecordUsesProjectConfig(): void
    {
        $this->git->commitFile('src/DemoService.php', "<?php\nnamespace App\\Service;\nfinal class DemoService {}\n", 'Add DemoService');
        $this->git->runGit(['push', '-u', 'origin', 'main']);

        $baseClover = $this->git->repoDir . '/build/base.xml';
        mkdir($this->git->repoDir . '/build', 0777, true);
        file_put_contents($baseClover, CloverXmlBuilder::simple($this->git->repoDir, 20, 18));

        file_put_contents($this->git->repoDir . '/quality-notes.json', json_encode([
            'clover' => 'build/base.xml',
            'source' => ['src'],
            'ref' => 'team-quality',
            'baseBranch' => 'main',
            'strategy' => 'merge-base',
            'gitlabCodequality' => 'build/gl-report.json',
            'sarif' => 'build/quality.sarif',
            'gates' => [
                'maxDrop' => 0,
            ],
        ], JSON_THROW_ON_ERROR));

        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        $recordTester = TestContainerFactory::createCommandTester('record', $storage);
        self::assertSame(Command::SUCCESS, $recordTester->execute([
            '--workspace' => $this->git->repoDir,
            '--no-fetch' => true,
        ]));
        self::assertNotNull($storage->readNote('HEAD', 'team-quality'));
    }

    public function testDiscoversRepoRootConfigFromSubdirectory(): void
    {
        $this->git->commitFile('src/DemoService.php', "<?php\nnamespace App\\Service;\nfinal class DemoService {}\n", 'Add DemoService');
        mkdir($this->git->repoDir . '/build', 0777, true);
        file_put_contents($this->git->repoDir . '/build/base.xml', CloverXmlBuilder::simple($this->git->repoDir, 20, 18));
        file_put_contents($this->git->repoDir . '/quality-notes.json', json_encode([
            'clover' => 'build/base.xml',
            'source' => ['src'],
            'baseBranch' => 'main',
        ], JSON_THROW_ON_ERROR));

        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        $originalCwd = getcwd();
        self::assertIsString($originalCwd);

        try {
            chdir($this->git->repoDir . '/src');
            self::assertSame(Command::SUCCESS, TestContainerFactory::createCommandTester('record', $storage)->execute([
                '--no-fetch' => true,
            ]));
            self::assertNotNull($storage->readNote('HEAD'));
        } finally {
            chdir($originalCwd);
        }
    }

    public function testRecordStripsForeignCloverRoot(): void
    {
        $this->git->commitFile('src/helpers.php', "<?php\nfunction helper(): int { return 1; }\n", 'Add helpers');

        $baseClover = $this->git->rootDir . '/foreign-base.xml';
        file_put_contents($baseClover, <<<'XML'
        <?xml version="1.0" encoding="UTF-8"?>
        <coverage generated="1700000000">
          <project timestamp="1700000000">
            <file name="/app/src/helpers.php">
              <line num="2" type="method" name="helper" complexity="1" crap="1.0" count="1"/>
              <metrics statements="10" coveredstatements="10"/>
            </file>
            <metrics statements="10" coveredstatements="10"/>
          </project>
        </coverage>
        XML);

        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        self::assertSame(Command::SUCCESS, TestContainerFactory::createCommandTester('record', $storage)->execute([
            '--clover' => $baseClover,
            '--source' => ['src'],
            '--workspace' => $this->git->repoDir,
            '--clover-root' => '/app',
            '--no-fetch' => true,
        ]));
        $recorded = $storage->readNote('HEAD');
        self::assertNotNull($recorded?->coverage);
        self::assertArrayHasKey('src/helpers.php', $recorded->coverage->items);
    }

    public function testRecordPhpStanBaselineDebtAndMerging(): void
    {
        mkdir($this->git->repoDir . '/src', 0777, true);
        file_put_contents($this->git->repoDir . '/src/Alpha.php', "<?php\nfinal class Alpha {}\n");
        $baseline1 = $this->git->repoDir . '/phpstan-baseline.neon';
        $baseline2 = $this->git->repoDir . '/phpstan-extra.neon';
        file_put_contents($baseline1, "parameters:\n    ignoreErrors:\n        - { message: '#a#', count: 2, path: src/Alpha.php }\n");
        file_put_contents($baseline2, "parameters:\n    ignoreErrors:\n        - { message: '#b#', count: 1, path: src/Beta.php }\n");

        $clover = $this->git->repoDir . '/coverage.xml';
        file_put_contents($clover, CloverXmlBuilder::simple($this->git->repoDir, 10, 8));

        $this->git->runGit(['add', '.']);
        $this->git->runGit(['commit', '-m', 'Initial commit with phpstan baseline']);
        $this->git->runGit(['push', '-u', 'origin', 'main']);

        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        $recordTester = TestContainerFactory::createCommandTester('record', $storage);

        // Missing baseline file fails fast
        self::assertSame(Command::FAILURE, $recordTester->execute([
            '--phpstan-baseline' => [$this->git->repoDir . '/missing.neon'],
            '--workspace' => $this->git->repoDir,
            '--no-fetch' => true,
        ]));
        self::assertStringContainsString('does not exist or is not readable', $recordTester->getDisplay());

        // Record coverage first, then record repeatable phpstan baselines on the same commit (merges cleanly)
        self::assertSame(Command::SUCCESS, $recordTester->execute([
            '--clover' => $clover,
            '--workspace' => $this->git->repoDir,
            '--no-fetch' => true,
        ]));
        self::assertSame(Command::SUCCESS, $recordTester->execute([
            '--phpstan-baseline' => [$baseline1, $baseline2],
            '--workspace' => $this->git->repoDir,
            '--push' => true,
        ]));
        self::assertStringContainsString('debt 3 (phpstan: 3)', $recordTester->getDisplay());

        $merged = $storage->readNote('HEAD');
        self::assertNotNull($merged?->coverage);
        self::assertNotNull($merged->debt);
        self::assertSame(3, $merged->debt->total);
    }

    public function testRecordPsalmBaselineAndMultiToolMerging(): void
    {
        mkdir($this->git->repoDir . '/src', 0777, true);
        file_put_contents($this->git->repoDir . '/src/Alpha.php', "<?php\nfinal class Alpha {}\n");
        $psalmBaseline = $this->git->repoDir . '/psalm-baseline.xml';
        $phpstanBaseline = $this->git->repoDir . '/phpstan-baseline.neon';

        file_put_contents($psalmBaseline, "<files><file src=\"src/Alpha.php\"><MixedAssignment><code>\$a</code><code>\$b</code></MixedAssignment></file></files>\n");
        file_put_contents($phpstanBaseline, "parameters:\n    ignoreErrors:\n        - { message: '#a#', count: 4, path: src/Alpha.php }\n");

        $this->git->runGit(['add', '.']);
        $this->git->runGit(['commit', '-m', 'Initial commit']);

        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        $recordTester = TestContainerFactory::createCommandTester('record', $storage);

        // Missing Psalm baseline fails fast
        self::assertSame(Command::FAILURE, $recordTester->execute([
            '--psalm-baseline' => [$this->git->repoDir . '/missing-psalm.xml'],
            '--workspace' => $this->git->repoDir,
            '--no-fetch' => true,
        ]));
        self::assertStringContainsString('does not exist or is not readable', $recordTester->getDisplay());

        // Separate record runs on the same commit merge phpstan + psalm
        self::assertSame(Command::SUCCESS, $recordTester->execute([
            '--phpstan-baseline' => [$phpstanBaseline],
            '--workspace' => $this->git->repoDir,
            '--no-fetch' => true,
        ]));
        self::assertSame(Command::SUCCESS, $recordTester->execute([
            '--psalm-baseline' => [$psalmBaseline],
            '--workspace' => $this->git->repoDir,
            '--no-fetch' => true,
        ]));

        $mainNote = $storage->readNote('HEAD');
        self::assertNotNull($mainNote?->debt);
        self::assertSame(6, $mainNote->debt->total);
        self::assertSame(['phpstan', 'psalm'], array_keys($mainNote->debt->tools));
    }

    public function testRecordDeptracBaselineAndMultiToolMerging(): void
    {
        mkdir($this->git->repoDir . '/src', 0777, true);
        file_put_contents($this->git->repoDir . '/src/Alpha.php', "<?php\nnamespace App;\nfinal class Alpha {}\n");
        $deptracBaseline = $this->git->repoDir . '/deptrac.baseline.yaml';
        $phpstanBaseline = $this->git->repoDir . '/phpstan-baseline.neon';

        file_put_contents($deptracBaseline, "deptrac:\n  skip_violations:\n    App\\Alpha:\n      - App\\Beta\n");
        file_put_contents($phpstanBaseline, "parameters:\n    ignoreErrors:\n        - { message: '#a#', count: 2, path: src/Alpha.php }\n");

        $this->git->runGit(['add', '.']);
        $this->git->runGit(['commit', '-m', 'Initial commit']);

        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        $recordTester = TestContainerFactory::createCommandTester('record', $storage);

        // Missing Deptrac baseline fails fast
        self::assertSame(Command::FAILURE, $recordTester->execute([
            '--deptrac-baseline' => [$this->git->repoDir . '/missing-deptrac.yaml'],
            '--workspace' => $this->git->repoDir,
            '--no-fetch' => true,
        ]));
        self::assertStringContainsString('does not exist or is not readable', $recordTester->getDisplay());

        // Merge PHPStan + Deptrac on the same commit
        self::assertSame(Command::SUCCESS, $recordTester->execute([
            '--phpstan-baseline' => [$phpstanBaseline],
            '--workspace' => $this->git->repoDir,
            '--no-fetch' => true,
        ]));
        self::assertSame(Command::SUCCESS, $recordTester->execute([
            '--deptrac-baseline' => [$deptracBaseline],
            '--workspace' => $this->git->repoDir,
            '--no-fetch' => true,
        ]));

        $mainNote = $storage->readNote('HEAD');
        self::assertNotNull($mainNote?->debt);
        self::assertSame(3, $mainNote->debt->total);
        self::assertSame(['deptrac', 'phpstan'], array_keys($mainNote->debt->tools));

        // Ensure Snapshot helper integration works as expected
        $sha = $this->git->commitSnapshot(
            $storage,
            'src/Extra.php',
            'Snapshot commit',
            new QualitySnapshot(coverage: new CoverageSummary(new ItemMetrics(10, 9))),
        );
        self::assertSame(90.0, $storage->readNote($sha)?->coverage?->project->percentage);
    }
}
