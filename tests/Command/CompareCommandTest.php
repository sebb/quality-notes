<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Command;

use PHPUnit\Framework\TestCase;
use Sebb\QualityNotes\Coverage\CoverageSummary;
use Sebb\QualityNotes\Coverage\ItemMetrics;
use Sebb\QualityNotes\Debt\DebtSummary;
use Sebb\QualityNotes\Debt\ToolDebtSummary;
use Sebb\QualityNotes\Git\BaselineResolutionStrategy;
use Sebb\QualityNotes\Snapshot\MetricSection;
use Sebb\QualityNotes\Snapshot\QualitySnapshot;
use Sebb\QualityNotes\Tests\Support\CloverXmlBuilder;
use Sebb\QualityNotes\Tests\Support\GitRepository;
use Sebb\QualityNotes\Tests\Support\TestContainerFactory;
use Symfony\Component\Console\Command\Command;

final class CompareCommandTest extends TestCase
{
    private GitRepository $git;

    protected function setUp(): void
    {
        $this->git = GitRepository::create('quality-notes-compare-command', withRemote: true);
    }

    protected function tearDown(): void
    {
        $this->git->cleanup();
    }

    public function testCompareFetchAndFormatsWithQualityGates(): void
    {
        $storage = TestContainerFactory::createStorage($this->git->repoDir);

        // 1. Commit 1 on main (80% coverage) pushed to origin
        $commit1Sha = $this->git->commitSnapshot(
            $storage,
            'file.txt',
            'Initial commit on main',
            new QualitySnapshot(coverage: new CoverageSummary(new ItemMetrics(100, 80))),
            content: "commit 1\n",
        );
        $this->git->runGit(['push', '-u', 'origin', 'main']);

        // 2. Commit 2 on main (82% coverage) pushed to origin
        $commit2Sha = $this->git->commitSnapshot(
            $storage,
            'file.txt',
            'Second commit on main',
            new QualitySnapshot(coverage: new CoverageSummary(new ItemMetrics(100, 82))),
            content: "commit 2\n",
        );
        $this->git->runGit(['push', 'origin', 'main']);
        $storage->pushNotes();

        // 3. Commit 3 on main WITHOUT a coverage note
        $this->git->commitFile('file.txt', "commit 3\n", 'Docs commit without coverage note');
        $this->git->runGit(['push', 'origin', 'main']);

        // 4. Branch off main for a feature PR and delete local notes ref so CompareCommand must fetch
        $this->git->runGit(['checkout', '-b', 'feature/improve-tests']);
        $this->git->commitFile('file.txt', "feature commit\n", 'Add feature tests');
        $this->git->runGit(['update-ref', '-d', 'refs/notes/quality']);

        // 5. Compare current coverage (85%) against origin/main in markdown, console, and json formats
        $cloverCurrent = $this->git->repoDir . '/coverage-current.xml';
        file_put_contents($cloverCurrent, CloverXmlBuilder::simple(
            $this->git->repoDir,
            100,
            85,
            'src/Service/DemoService.php',
            'App\\Service\\DemoService',
            'App\\Service',
        ));

        $compareTester = TestContainerFactory::createCommandTester('compare', $storage);
        $markdownExit = $compareTester->execute([
            '--clover' => $cloverCurrent,
            '--base' => 'origin/main',
            '--workspace' => $this->git->repoDir,
            '--format' => 'markdown',
            '--max-drop' => '0',
            '--fail-under' => '80',
        ]);
        self::assertSame(Command::SUCCESS, $markdownExit);
        $markdownDisplay = $compareTester->getDisplay();
        self::assertStringContainsString('### 🟢 Test Coverage: 85.00% (+3.00%)', $markdownDisplay);
        self::assertStringContainsString('Up from 82.00% vs `', $markdownDisplay);
        self::assertStringContainsString('*(1 commit behind target)*', $markdownDisplay);

        $resolved = $storage->resolveBaseline(
            'origin/main',
            BaselineResolutionStrategy::MergeBase,
            requiredSection: MetricSection::Coverage,
        );
        self::assertNotNull($resolved);
        self::assertSame($commit2Sha, $resolved->commitSha);
        self::assertSame(1, $resolved->commitsBehindTarget);

        $consoleExit = $compareTester->execute([
            '--clover' => $cloverCurrent,
            '--base' => 'origin/main',
            '--workspace' => $this->git->repoDir,
            '--no-fetch' => true,
            '--format' => 'console',
        ]);
        self::assertSame(Command::SUCCESS, $consoleExit);
        self::assertStringContainsString('Test Coverage: 82.00% ➔ 85.00%', $compareTester->getDisplay());

        $jsonExit = $compareTester->execute([
            '--clover' => $cloverCurrent,
            '--base' => $commit1Sha,
            '--strategy' => 'direct',
            '--workspace' => $this->git->repoDir,
            '--no-fetch' => true,
            '--format' => 'json',
        ]);
        self::assertSame(Command::SUCCESS, $jsonExit);
        $decodedJson = json_decode($compareTester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decodedJson);
        self::assertIsArray($decodedJson['coverage']);
        self::assertSame($commit1Sha, $decodedJson['coverage']['baseline_commit']);
        self::assertSame(5.0, $decodedJson['coverage']['project_percentage_delta']);

        // 6. Verify --max-drop and --fail-under failures
        $cloverDropped = $this->git->repoDir . '/coverage-dropped.xml';
        file_put_contents($cloverDropped, CloverXmlBuilder::simple(
            $this->git->repoDir,
            100,
            75,
            'src/Service/DemoService.php',
            'App\\Service\\DemoService',
            'App\\Service',
        ));

        $dropExit = $compareTester->execute([
            '--clover' => $cloverDropped,
            '--base' => 'origin/main',
            '--workspace' => $this->git->repoDir,
            '--no-fetch' => true,
            '--max-drop' => '2.0',
        ]);
        self::assertSame(Command::FAILURE, $dropExit);
        self::assertStringContainsString('exceeds the maximum allowed drop', $compareTester->getDisplay());

        $failUnderExit = $compareTester->execute([
            '--clover' => $cloverDropped,
            '--base' => 'origin/main',
            '--workspace' => $this->git->repoDir,
            '--no-fetch' => true,
            '--fail-under' => '80.0',
        ]);
        self::assertSame(Command::FAILURE, $failUnderExit);
        self::assertStringContainsString('below the required minimum threshold', $compareTester->getDisplay());
    }

    public function testCompareErrorPaths(): void
    {
        $this->git->commitFile('file.txt', "init\n", 'Init');

        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        $compareTester = TestContainerFactory::createCommandTester('compare', $storage);

        $noCollectorCompareExit = $compareTester->execute([
            '--workspace' => $this->git->repoDir,
        ]);
        self::assertSame(Command::FAILURE, $noCollectorCompareExit);
        self::assertStringContainsString('No metric inputs provided', $compareTester->getDisplay());

        $missingCompareExit = $compareTester->execute([
            '--clover' => $this->git->repoDir . '/missing.xml',
            '--workspace' => $this->git->repoDir,
        ]);
        self::assertSame(Command::FAILURE, $missingCompareExit);
    }

    public function testAbortsWhenFetchNotesFails(): void
    {
        $this->git->commitFile('app.txt', "init\n", 'Init');

        $clover = $this->git->repoDir . '/coverage.xml';
        file_put_contents($clover, CloverXmlBuilder::simple($this->git->repoDir, 10, 8));

        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        $compareTester = TestContainerFactory::createCommandTester('compare', $storage);
        $compareExit = $compareTester->execute([
            '--clover' => $clover,
            '--workspace' => $this->git->repoDir,
            '--remote' => 'nonexistent-remote',
        ]);
        self::assertSame(Command::FAILURE, $compareExit);
        self::assertStringContainsString('Failed to synchronize quality notes from remote "nonexistent-remote".', $compareTester->getDisplay());
    }

    public function testCompareSkipsUnsupportedFutureVersionAndIgnoresLegacyFlatNotes(): void
    {
        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        $this->git->commitSnapshot(
            $storage,
            'app.txt',
            'Commit 1 v1 coverage',
            new QualitySnapshot(coverage: new CoverageSummary(new ItemMetrics(100, 80))),
            content: "v1\n",
        );

        $commit2Sha = $this->git->commitFile('app.txt', "v2\n", 'Commit 2 v2 note');
        $this->git->runGit(['notes', '--ref=quality', 'add', '-f', '-m', '{"version":2,"coverage":{"project":{"statements":100,"covered":95,"percentage":95.0}}}', $commit2Sha]);
        $this->git->runGit(['push', '-u', 'origin', 'main']);

        // Compare against origin/main skips Commit 2's v2 note and falls back to Commit 1 (80%)
        $this->git->runGit(['checkout', '-b', 'feature/after-v2']);
        $cloverCurrent = $this->git->repoDir . '/coverage-current.xml';
        file_put_contents($cloverCurrent, CloverXmlBuilder::simple($this->git->repoDir, 100, 85));

        $compareTester = TestContainerFactory::createCommandTester('compare', $storage);
        $compareExit = $compareTester->execute([
            '--clover' => $cloverCurrent,
            '--base' => 'origin/main',
            '--workspace' => $this->git->repoDir,
            '--format' => 'console',
            '--no-fetch' => true,
        ]);
        self::assertSame(Command::SUCCESS, $compareExit);
        self::assertStringContainsString('Test Coverage: 80.00% ➔ 85.00%', $compareTester->getDisplay());

        // Legacy flat note is ignored as baseline
        $this->git->runGit(['checkout', '--orphan', 'legacy-only']);
        $commit3Sha = $this->git->commitFile('app.txt', "legacy\n", 'Commit 3 legacy note');
        $legacyJson = '{"project":{"statements":100,"covered":80,"percentage":80.0},"items":{},"version":1}';
        $this->git->runGit(['notes', '--ref=quality', 'add', '-f', '-m', $legacyJson, $commit3Sha]);

        $noBaselineExit = $compareTester->execute([
            '--clover' => $cloverCurrent,
            '--base' => $commit3Sha,
            '--strategy' => 'direct',
            '--workspace' => $this->git->repoDir,
            '--no-fetch' => true,
        ]);
        self::assertSame(Command::SUCCESS, $noBaselineExit);
        self::assertStringContainsString('no baseline note found', $compareTester->getDisplay());
    }

    public function testCompareAndQualityGatesWithSourceAnalysisAndCrap(): void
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
        self::assertSame(Command::SUCCESS, TestContainerFactory::createCommandTester('record', $storage)->execute([
            '--clover' => $cloverBase,
            '--source' => ['src'],
            '--workspace' => $this->git->repoDir,
            '--push' => true,
        ]));

        // Feature branch degrades complexity, type coverage, and CRAP
        $this->git->runGit(['checkout', '-b', 'feature/regress']);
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

        $cloverCurr = $this->git->repoDir . '/clover-curr.xml';
        file_put_contents($cloverCurr, CloverXmlBuilder::withCrap($this->git->repoDir, 100, 82, 42.0));

        $compareTester = TestContainerFactory::createCommandTester('compare', $storage);
        $mdExit = $compareTester->execute([
            '--clover' => $cloverCurr,
            '--source' => ['src'],
            '--base' => 'origin/main',
            '--workspace' => $this->git->repoDir,
            '--format' => 'markdown',
            '--no-fetch' => true,
        ]);
        self::assertSame(Command::SUCCESS, $mdExit);
        $md = $compareTester->getDisplay();
        self::assertStringContainsString('### 📊 Quality Summary', $md);
        self::assertStringContainsString('| 💩 Max CRAP | 12.00 | 42.00 (1 > 30) | 🔴 **+30.00** |', $md);
        self::assertStringContainsString('| 🧠 Cognitive Complexity |', $md);
        self::assertStringContainsString('| 🧩 Type Coverage | 100.00% | 0.00% (0/2) | 🔴 **-100.00%** |', $md);

        // Source-only compare works without --clover
        $sourceOnlyCompareExit = $compareTester->execute([
            '--source' => ['src'],
            '--base' => 'origin/main',
            '--workspace' => $this->git->repoDir,
            '--format' => 'console',
            '--no-fetch' => true,
        ]);
        self::assertSame(Command::SUCCESS, $sourceOnlyCompareExit);
        self::assertStringContainsString('Cognitive Complexity:', $compareTester->getDisplay());
        self::assertStringNotContainsString('Test Coverage:', $compareTester->getDisplay());

        // Mismatched quality gates without their corresponding collector fail cleanly
        $covGateWithoutCloverExit = $compareTester->execute([
            '--source' => ['src'],
            '--base' => 'origin/main',
            '--workspace' => $this->git->repoDir,
            '--max-drop' => '0',
            '--no-fetch' => true,
        ]);
        self::assertSame(Command::FAILURE, $covGateWithoutCloverExit);
        self::assertStringContainsString('require --clover', $compareTester->getDisplay());

        $astGateWithoutSourceExit = $compareTester->execute([
            '--clover' => $cloverCurr,
            '--base' => 'origin/main',
            '--workspace' => $this->git->repoDir,
            '--max-cognitive-complexity' => '5',
            '--no-fetch' => true,
        ]);
        self::assertSame(Command::FAILURE, $astGateWithoutSourceExit);
        self::assertStringContainsString('require --source', $compareTester->getDisplay());

        // Check all quality gates
        $gates = [
            ['--max-cognitive-complexity' => '5', 'expected' => 'Max cognitive complexity (6) exceeds'],
            ['--max-complexity-increase' => '3', 'expected' => 'Max cognitive complexity increased by 6'],
            ['--min-type-coverage' => '50', 'expected' => 'Type coverage (0.00%) is below'],
            ['--max-type-coverage-drop' => '10', 'expected' => 'Type coverage dropped by 100.00%'],
            ['--max-crap' => '30', 'expected' => 'Max CRAP index (42.00) exceeds'],
        ];

        foreach ($gates as $gate) {
            $args = [
                '--clover' => $cloverCurr,
                '--source' => ['src'],
                '--base' => 'origin/main',
                '--workspace' => $this->git->repoDir,
                '--no-fetch' => true,
            ];
            foreach ($gate as $key => $val) {
                if ($key !== 'expected') {
                    $args[$key] = $val;
                }
            }

            $gateExit = $compareTester->execute($args);
            self::assertSame(Command::FAILURE, $gateExit);
            self::assertStringContainsString($gate['expected'], $compareTester->getDisplay());
        }
    }

    public function testCompareNewFileCoverageThresholdHighlightsAndValidates(): void
    {
        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        $this->git->commitSnapshot(
            $storage,
            'src/Service/DemoService.php',
            'Baseline',
            new QualitySnapshot(coverage: new CoverageSummary(new ItemMetrics(100, 80))),
            content: "<?php\n",
        );
        $this->git->runGit(['push', '-u', 'origin', 'main']);
        $storage->pushNotes();

        $this->git->runGit(['checkout', '-b', 'feature/new-low-file']);

        $cloverWithNewFile = $this->git->repoDir . '/clover-new.xml';
        file_put_contents($cloverWithNewFile, <<<XML
        <?xml version="1.0" encoding="UTF-8"?>
        <coverage generated="1700000000">
          <project timestamp="1700000000">
            <file name="{$this->git->repoDir}/src/Service/DemoService.php">
              <class name="App\\Service\\DemoService" namespace="App\\Service">
                <metrics statements="100" coveredstatements="80"/>
              </class>
              <metrics statements="100" coveredstatements="80"/>
            </file>
            <file name="{$this->git->repoDir}/src/Service/NewPartialService.php">
              <class name="App\\Service\\NewPartialService" namespace="App\\Service">
                <metrics statements="20" coveredstatements="10"/>
              </class>
              <metrics statements="20" coveredstatements="10"/>
            </file>
            <metrics statements="120" coveredstatements="90"/>
          </project>
        </coverage>
        XML);

        $compareTester = TestContainerFactory::createCommandTester('compare', $storage);

        $markdownExit = $compareTester->execute([
            '--clover' => $cloverWithNewFile,
            '--base' => 'origin/main',
            '--workspace' => $this->git->repoDir,
            '--format' => 'markdown',
            '--new-file-coverage-threshold' => '80',
            '--no-fetch' => true,
        ]);
        self::assertSame(Command::SUCCESS, $markdownExit);
        self::assertStringContainsString('⚠️ **New (low coverage)**', $compareTester->getDisplay());

        $consoleExit = $compareTester->execute([
            '--clover' => $cloverWithNewFile,
            '--base' => 'origin/main',
            '--workspace' => $this->git->repoDir,
            '--format' => 'console',
            '--new-file-coverage-threshold' => '80',
            '--no-fetch' => true,
        ]);
        self::assertSame(Command::SUCCESS, $consoleExit);
        self::assertStringContainsString('NEW (LOW)', $compareTester->getDisplay());

        foreach (['-1', '101'] as $invalidThreshold) {
            $invalidExit = $compareTester->execute([
                '--clover' => $cloverWithNewFile,
                '--base' => 'origin/main',
                '--workspace' => $this->git->repoDir,
                '--new-file-coverage-threshold' => $invalidThreshold,
                '--no-fetch' => true,
            ]);
            self::assertSame(Command::FAILURE, $invalidExit);
            self::assertStringContainsString('must be between 0 and 100', $compareTester->getDisplay());
        }

        $sourceOnlyExit = $compareTester->execute([
            '--source' => ['src'],
            '--base' => 'origin/main',
            '--workspace' => $this->git->repoDir,
            '--new-file-coverage-threshold' => '80',
            '--no-fetch' => true,
        ]);
        self::assertSame(Command::FAILURE, $sourceOnlyExit);
        self::assertStringContainsString('require --clover', $compareTester->getDisplay());
    }

    public function testCompareExportsGitLabCodeQualityReportEvenWhenGateFails(): void
    {
        $this->git->commitFile('src/Worker.php', <<<'PHP'
<?php
declare(strict_types=1);
namespace App;
final class Worker {
    public function run(int $a, int $b, int $c, int $d): int {
        if ($a > 0) {
            if ($b > 0) {
                if ($c > 0) {
                    if ($d > 0) {
                        return 1;
                    }
                }
            }
        }
        return $a + $b + $c + $d;
    }
}
PHP, 'Add Worker');
        $this->git->runGit(['push', '-u', 'origin', 'main']);

        $sourceFile = $this->git->repoDir . '/src/Worker.php';
        $baseClover = $this->git->repoDir . '/base-clover.xml';
        file_put_contents($baseClover, CloverXmlBuilder::withCrap($this->git->repoDir, 20, 18, 5.0));

        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        self::assertSame(Command::SUCCESS, TestContainerFactory::createCommandTester('record', $storage)->execute([
            '--clover' => $baseClover,
            '--source' => [$sourceFile],
            '--workspace' => $this->git->repoDir,
            '--push' => true,
        ]));

        // Feature branch drops coverage and introduces CRAP hotspot > 30
        $this->git->runGit(['checkout', '-b', 'feat/crap-drop']);
        $headClover = $this->git->repoDir . '/head-clover.xml';
        file_put_contents($headClover, CloverXmlBuilder::withCrap($this->git->repoDir, 20, 10, 42.5));

        $reportPath = $this->git->rootDir . '/gl/gl-code-quality-report.json';
        $sarifPath = $this->git->rootDir . '/sarif/quality-notes.sarif';
        $compareTester = TestContainerFactory::createCommandTester('compare', $storage);
        $exitCode = $compareTester->execute([
            '--clover' => $headClover,
            '--source' => [$sourceFile],
            '--base' => 'origin/main',
            '--workspace' => $this->git->repoDir,
            '--no-fetch' => true,
            '--max-drop' => '0',
            '--gitlab-codequality' => $reportPath,
            '--sarif' => $sarifPath,
        ], ['capture_stderr_separately' => true]);

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertFileExists($reportPath);
        self::assertFileExists($sarifPath);

        /** @var list<array{location: array{path: string}}> $decoded */
        $decoded = json_decode((string) file_get_contents($reportPath), true, 512, JSON_THROW_ON_ERROR);
        self::assertNotEmpty($decoded);
        self::assertSame('src/Worker.php', $decoded[0]['location']['path']);

        /** @var array{version: string, runs: list<array{results: list<array{ruleId: string, locations: list<array{physicalLocation: array{artifactLocation: array{uri: string}}}>}>}>} $sarifDecoded */
        $sarifDecoded = json_decode((string) file_get_contents($sarifPath), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('2.1.0', $sarifDecoded['version']);
        self::assertNotEmpty($sarifDecoded['runs'][0]['results']);
        self::assertSame('src/Worker.php', $sarifDecoded['runs'][0]['results'][0]['locations'][0]['physicalLocation']['artifactLocation']['uri']);

        // Write failure returns Command::FAILURE cleanly
        $writeFailExit = $compareTester->execute([
            '--clover' => $headClover,
            '--base' => 'origin/main',
            '--workspace' => $this->git->repoDir,
            '--no-fetch' => true,
            '--gitlab-codequality' => $this->git->rootDir,
        ], ['capture_stderr_separately' => true]);
        self::assertSame(Command::FAILURE, $writeFailExit);
        self::assertStringContainsString('Failed to write GitLab Code Quality report', $compareTester->getErrorOutput());

        $sarifWriteFailExit = $compareTester->execute([
            '--clover' => $headClover,
            '--base' => 'origin/main',
            '--workspace' => $this->git->repoDir,
            '--no-fetch' => true,
            '--sarif' => $this->git->rootDir,
        ], ['capture_stderr_separately' => true]);
        self::assertSame(Command::FAILURE, $sarifWriteFailExit);
        self::assertStringContainsString('Failed to write SARIF report', $compareTester->getErrorOutput());
    }

    public function testCompareSkipsOutOfWorkspaceFilesInGitLabCodeQualityReport(): void
    {
        $this->git->commitFile('README.md', "# Demo\n", 'Initial commit');
        $this->git->runGit(['push', '-u', 'origin', 'main']);

        $outsideDir = $this->git->rootDir . '/outside';
        mkdir($outsideDir, 0777, true);
        $outsideFile = $outsideDir . '/Outside.php';
        file_put_contents($outsideFile, <<<'PHP'
<?php

declare(strict_types=1);

namespace App;

final class Outside
{
    public function complex(int $a, int $b, int $c, int $d, int $e): int
    {
        if ($a > 0) {
            if ($b > 0) {
                if ($c > 0) {
                    if ($d > 0) {
                        if ($e > 0) {
                            return 1;
                        }
                    }
                }
            }
        }

        return 0;
    }
}
PHP);

        $outsideClover = $this->git->rootDir . '/outside-clover.xml';
        file_put_contents($outsideClover, <<<XML
        <?xml version="1.0" encoding="UTF-8"?>
        <coverage generated="1700000000">
          <project timestamp="1700000000">
            <file name="{$outsideFile}">
              <class name="App\\Outside" namespace="App">
                <metrics statements="10" coveredstatements="0"/>
              </class>
              <line num="9" type="method" name="complex" complexity="6" crap="42.0" count="0"/>
              <metrics statements="10" coveredstatements="0"/>
            </file>
            <metrics statements="10" coveredstatements="0"/>
          </project>
        </coverage>
        XML);

        $reportPath = $this->git->rootDir . '/outside-report.json';
        $sarifPath = $this->git->rootDir . '/outside-report.sarif';
        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        $compareTester = TestContainerFactory::createCommandTester('compare', $storage);
        $exitCode = $compareTester->execute([
            '--clover' => $outsideClover,
            '--source' => [$outsideDir],
            '--base' => 'origin/main',
            '--workspace' => $this->git->repoDir,
            '--no-fetch' => true,
            '--gitlab-codequality' => $reportPath,
            '--sarif' => $sarifPath,
        ], ['capture_stderr_separately' => true]);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertFileExists($reportPath);
        self::assertFileExists($sarifPath);
        self::assertSame("[]\n", file_get_contents($reportPath));
        self::assertStringContainsString('Warning: Skipped 1 GitLab Code Quality finding(s) with non-repository-relative paths', $compareTester->getErrorOutput());
        self::assertStringContainsString('Warning: Skipped 1 SARIF finding(s) with non-repository-relative paths', $compareTester->getErrorOutput());
    }

    public function testCompareUsesProjectConfigWithCliPrecedence(): void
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
        self::assertSame(Command::SUCCESS, TestContainerFactory::createCommandTester('record', $storage)->execute([
            '--workspace' => $this->git->repoDir,
            '--no-fetch' => true,
        ]));

        $this->git->runGit(['checkout', '-b', 'feat/config-test']);
        $headClover = $this->git->repoDir . '/build/head.xml';
        file_put_contents($headClover, CloverXmlBuilder::simple($this->git->repoDir, 20, 10));

        // Discovered quality-notes.json enforces max-drop=0 and writes gitlab-codequality + sarif
        $compareTester = TestContainerFactory::createCommandTester('compare', $storage);
        $failExit = $compareTester->execute([
            '--clover' => $headClover,
            '--workspace' => $this->git->repoDir,
            '--no-fetch' => true,
        ], ['capture_stderr_separately' => true]);
        self::assertSame(Command::FAILURE, $failExit);
        self::assertStringContainsString('exceeds the maximum allowed drop of 0.00%', $compareTester->getErrorOutput());
        self::assertFileExists($this->git->repoDir . '/build/gl-report.json');
        self::assertFileExists($this->git->repoDir . '/build/quality.sarif');

        // CLI --max-drop overrides config gates.max-drop
        $passExit = $compareTester->execute([
            '--clover' => $headClover,
            '--workspace' => $this->git->repoDir,
            '--no-fetch' => true,
            '--max-drop' => '50',
        ], ['capture_stderr_separately' => true]);
        self::assertSame(Command::SUCCESS, $passExit);

        // Invalid explicit --config fails cleanly
        $badConfigExit = $compareTester->execute([
            '--config' => 'nonexistent.json',
            '--workspace' => $this->git->repoDir,
            '--no-fetch' => true,
        ], ['capture_stderr_separately' => true]);
        self::assertSame(Command::FAILURE, $badConfigExit);
        self::assertStringContainsString('does not exist or is not readable', $compareTester->getErrorOutput());
    }

    public function testDiscoversRepoRootConfigFromSubdirectoryAndResolvesSubdirectoryConfigSources(): void
    {
        mkdir($this->git->repoDir . '/build', 0777, true);
        mkdir($this->git->repoDir . '/config', 0777, true);

        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        $this->git->commitSnapshot(
            $storage,
            'src/DemoService.php',
            'Add DemoService',
            new QualitySnapshot(coverage: new CoverageSummary(new ItemMetrics(20, 18))),
            content: "<?php\nnamespace App\\Service;\nfinal class DemoService {}\n",
        );
        $this->git->runGit(['push', '-u', 'origin', 'main']);
        $storage->pushNotes();

        file_put_contents($this->git->repoDir . '/build/base.xml', CloverXmlBuilder::simple($this->git->repoDir, 20, 18));
        file_put_contents($this->git->repoDir . '/quality-notes.json', json_encode([
            'clover' => 'build/base.xml',
            'source' => ['src'],
            'baseBranch' => 'main',
        ], JSON_THROW_ON_ERROR));

        $originalCwd = getcwd();
        self::assertIsString($originalCwd);

        try {
            $this->git->runGit(['checkout', '-b', 'feat/subdir-config']);
            file_put_contents($this->git->repoDir . '/build/head.xml', CloverXmlBuilder::simple($this->git->repoDir, 20, 16));

            chdir($this->git->repoDir . '/src');
            $compareTester = TestContainerFactory::createCommandTester('compare', $storage);
            $subdirDefaultExit = $compareTester->execute([
                '--no-fetch' => true,
            ], ['capture_stderr_separately' => true]);
            self::assertSame(Command::SUCCESS, $subdirDefaultExit);
            self::assertStringContainsString('Test Coverage:', $compareTester->getDisplay());

            // Subdirectory config with relative clover and source paths resolves both against the config directory
            file_put_contents($this->git->repoDir . '/config/sub.json', json_encode([
                'clover' => '../build/head.xml',
                'source' => ['../src'],
                'baseBranch' => 'main',
                'gates' => ['maxDrop' => 0],
            ], JSON_THROW_ON_ERROR));

            chdir($this->git->repoDir . '/config');
            $subdirExplicitExit = $compareTester->execute([
                '--config' => 'sub.json',
                '--workspace' => $this->git->repoDir,
                '--no-fetch' => true,
            ], ['capture_stderr_separately' => true]);
            self::assertSame(Command::FAILURE, $subdirExplicitExit);
            self::assertStringContainsString('exceeds the maximum allowed drop of 0.00%', $compareTester->getErrorOutput());
        } finally {
            chdir($originalCwd);
        }
    }

    public function testCompareStripsForeignCloverRootForGitLabCodeQuality(): void
    {
        $this->git->commitFile('src/helpers.php', "<?php\nfunction helper(): int { return 1; }\n", 'Add helpers');
        $this->git->runGit(['push', '-u', 'origin', 'main']);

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
            '--push' => true,
        ]));

        $this->git->runGit(['checkout', '-b', 'feat/foreign-clover']);
        $headClover = $this->git->rootDir . '/foreign-head.xml';
        file_put_contents($headClover, <<<'XML'
        <?xml version="1.0" encoding="UTF-8"?>
        <coverage generated="1700000000">
          <project timestamp="1700000000">
            <file name="/app/src/helpers.php">
              <line num="2" type="method" name="helper" complexity="6" crap="42.0" count="0"/>
              <metrics statements="10" coveredstatements="5"/>
            </file>
            <metrics statements="10" coveredstatements="5"/>
          </project>
        </coverage>
        XML);

        file_put_contents($this->git->repoDir . '/quality-notes.json', json_encode([
            'cloverRoot' => '/app',
            'source' => ['src'],
            'baseBranch' => 'main',
        ], JSON_THROW_ON_ERROR));

        $reportPath = $this->git->rootDir . '/foreign-gl.json';
        $compareTester = TestContainerFactory::createCommandTester('compare', $storage);
        $exitCode = $compareTester->execute([
            '--clover' => $headClover,
            '--workspace' => $this->git->repoDir,
            '--no-fetch' => true,
            '--gitlab-codequality' => $reportPath,
        ], ['capture_stderr_separately' => true]);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertSame('', $compareTester->getErrorOutput());
        /** @var list<array{location: array{path: string}}> $decoded */
        $decoded = json_decode((string) file_get_contents($reportPath), true, 512, JSON_THROW_ON_ERROR);
        self::assertNotEmpty($decoded);
        foreach ($decoded as $finding) {
            self::assertSame('src/helpers.php', $finding['location']['path']);
        }
    }

    public function testCompareEnforcesMaxMixedTypesAndMaxMixedTypesIncreaseGates(): void
    {
        $this->git->commitFile('src/Sample.php', <<<'PHP'
        <?php

        namespace App;

        final class Sample
        {
            public function run(mixed $a): int
            {
                return $a !== null ? 1 : 0;
            }
        }
        PHP, 'Base with 1 mixed');
        $this->git->runGit(['push', '-u', 'origin', 'main']);

        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        self::assertSame(Command::SUCCESS, TestContainerFactory::createCommandTester('record', $storage)->execute([
            '--source' => ['src'],
            '--workspace' => $this->git->repoDir,
            '--push' => true,
        ]));

        $this->git->runGit(['checkout', '-b', 'feature/add-mixed']);
        $this->git->commitFile('src/Sample.php', <<<'PHP'
        <?php

        namespace App;

        final class Sample
        {
            public function run(mixed $a, mixed $b): mixed
            {
                return $a ?? $b;
            }
        }
        PHP, 'Add more mixed types');

        $compareTester = TestContainerFactory::createCommandTester('compare', $storage);

        // Passes when within thresholds
        self::assertSame(Command::SUCCESS, $compareTester->execute([
            '--source' => ['src'],
            '--base' => 'origin/main',
            '--workspace' => $this->git->repoDir,
            '--max-mixed-types' => '3',
            '--max-mixed-types-increase' => '2',
            '--no-fetch' => true,
        ]));

        // Fails --max-mixed-types
        self::assertSame(Command::FAILURE, $compareTester->execute([
            '--source' => ['src'],
            '--base' => 'origin/main',
            '--workspace' => $this->git->repoDir,
            '--max-mixed-types' => '2',
            '--no-fetch' => true,
        ]));
        self::assertStringContainsString('Mixed type declarations (3) exceed the maximum allowed threshold of 2.', $compareTester->getDisplay());

        // Fails --max-mixed-types-increase
        self::assertSame(Command::FAILURE, $compareTester->execute([
            '--source' => ['src'],
            '--base' => 'origin/main',
            '--workspace' => $this->git->repoDir,
            '--max-mixed-types-increase' => '0',
            '--no-fetch' => true,
        ]));
        self::assertStringContainsString('Mixed type declarations increased by 2 (from 1 to 3), which exceeds the maximum allowed increase of 0.', $compareTester->getDisplay());

        // Fails validation when negative
        foreach (['--max-mixed-types', '--max-mixed-types-increase'] as $flag) {
            self::assertSame(Command::FAILURE, $compareTester->execute([
                '--source' => ['src'],
                '--base' => 'origin/main',
                '--workspace' => $this->git->repoDir,
                $flag => '-1',
                '--no-fetch' => true,
            ]));
            self::assertStringContainsString('must be greater than or equal to 0', $compareTester->getDisplay());
        }

        // Fails validation without --source
        $clover = $this->git->repoDir . '/clover.xml';
        file_put_contents($clover, CloverXmlBuilder::simple($this->git->repoDir, 10, 10));
        self::assertSame(Command::FAILURE, $compareTester->execute([
            '--clover' => $clover,
            '--base' => 'origin/main',
            '--workspace' => $this->git->repoDir,
            '--max-mixed-types-increase' => '0',
            '--no-fetch' => true,
        ]));
        self::assertStringContainsString('require --source', $compareTester->getDisplay());

        // Legacy baseline note without "mixed" skips --max-mixed-types-increase with a warning
        $legacyNote = json_encode([
            'version' => 1,
            'types' => [
                'project' => [
                    'typed' => 2,
                    'total' => 2,
                    'percentage' => 100.0,
                    'params' => ['typed' => 1, 'total' => 1, 'percentage' => 100.0],
                    'returns' => ['typed' => 1, 'total' => 1, 'percentage' => 100.0],
                    'properties' => ['typed' => 0, 'total' => 0, 'percentage' => 100.0],
                    'constants' => ['typed' => 0, 'total' => 0, 'percentage' => 100.0],
                ],
                'items' => [
                    'App\\Sample' => ['typed' => 2, 'total' => 2, 'percentage' => 100.0],
                ],
            ],
        ], JSON_THROW_ON_ERROR);
        $this->git->runGit(['notes', '--ref=quality', 'add', '-f', '-m', $legacyNote, 'origin/main']);

        self::assertSame(Command::SUCCESS, $compareTester->execute([
            '--source' => ['src'],
            '--base' => 'origin/main',
            '--workspace' => $this->git->repoDir,
            '--max-mixed-types-increase' => '0',
            '--no-fetch' => true,
        ]));
        self::assertStringContainsString('Skipping --max-mixed-types-increase because the baseline quality note predates mixed-type tracking.', $compareTester->getDisplay());
    }

    public function testComparePhpStanBaselineDebtAndGates(): void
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
        $storage->recordNote(new QualitySnapshot(
            coverage: new CoverageSummary(new ItemMetrics(10, 8)),
            debt: new DebtSummary(tools: ['phpstan' => new ToolDebtSummary(total: 3, items: ['src/Alpha.php' => 2, 'src/Beta.php' => 1])]),
        ));

        // Feature branch increases debt
        $this->git->runGit(['checkout', '-b', 'feat/more-debt']);
        file_put_contents($baseline1, "parameters:\n    ignoreErrors:\n        - { message: '#a#', count: 4, path: src/Alpha.php }\n        - { message: '#c#', count: 1, path: src/NewFile.php }\n");

        $compareTester = TestContainerFactory::createCommandTester('compare', $storage);

        // Missing baseline file fails fast on compare
        self::assertSame(Command::FAILURE, $compareTester->execute([
            '--phpstan-baseline' => [$this->git->repoDir . '/missing.neon'],
            '--workspace' => $this->git->repoDir,
            '--no-fetch' => true,
        ]));
        self::assertStringContainsString('does not exist or is not readable', $compareTester->getDisplay());

        // Passing comparison (console + markdown)
        self::assertSame(Command::SUCCESS, $compareTester->execute([
            '--phpstan-baseline' => [$baseline1, $baseline2],
            '--workspace' => $this->git->repoDir,
            '--no-fetch' => true,
            '--max-debt' => '6',
            '--max-debt-increase' => '3',
        ]));
        self::assertStringContainsString('Baseline Debt: 3 ➔ 6 (+3', $compareTester->getDisplay());

        self::assertSame(Command::SUCCESS, $compareTester->execute([
            '--phpstan-baseline' => [$baseline1, $baseline2],
            '--workspace' => $this->git->repoDir,
            '--no-fetch' => true,
            '--format' => 'markdown',
        ]));
        self::assertStringContainsString('| 🧱 Baseline Debt | 3 | 6 (phpstan: 6) | 🔴 **+3** |', $compareTester->getDisplay());

        // Failing --max-debt-increase gate
        self::assertSame(Command::FAILURE, $compareTester->execute([
            '--phpstan-baseline' => [$baseline1, $baseline2],
            '--workspace' => $this->git->repoDir,
            '--no-fetch' => true,
            '--max-debt-increase' => '1',
        ]));
        self::assertStringContainsString('Baseline debt increased by 3', $compareTester->getDisplay());

        // Base note without debt emits visible warning when --max-debt-increase is configured
        $this->git->runGit(['checkout', '-b', 'feat/no-debt-base', 'main']);
        $this->git->runGit(['notes', '--ref=quality', 'remove', 'main']);
        $storage->recordNote(new QualitySnapshot(coverage: new CoverageSummary(new ItemMetrics(10, 8))), 'main');

        self::assertSame(Command::SUCCESS, $compareTester->execute([
            '--phpstan-baseline' => [$baseline1],
            '--workspace' => $this->git->repoDir,
            '--no-fetch' => true,
            '--max-debt-increase' => '0',
        ]));
        self::assertStringContainsString('Skipping --max-debt-increase because no comparable baseline debt note was found.', $compareTester->getDisplay());
    }

    public function testComparePsalmBaselineAndMultiToolMerging(): void
    {
        mkdir($this->git->repoDir . '/src', 0777, true);
        file_put_contents($this->git->repoDir . '/src/Alpha.php', "<?php\nfinal class Alpha {}\n");
        $psalmBaseline = $this->git->repoDir . '/psalm-baseline.xml';
        $psalmExtra = $this->git->repoDir . '/psalm-extra.xml';
        $phpstanBaseline = $this->git->repoDir . '/phpstan-baseline.neon';

        file_put_contents($psalmBaseline, "<files><file src=\"src/Alpha.php\"><MixedAssignment><code>\$a</code><code>\$b</code></MixedAssignment></file></files>\n");
        file_put_contents($psalmExtra, "<files><file src=\"src/Alpha.php\"><UnusedVariable occurrences=\"1\"/></file></files>\n");
        file_put_contents($phpstanBaseline, "parameters:\n    ignoreErrors:\n        - { message: '#a#', count: 4, path: src/Alpha.php }\n");

        $this->git->runGit(['add', '.']);
        $this->git->runGit(['commit', '-m', 'Initial commit']);

        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        $recordTester = TestContainerFactory::createCommandTester('record', $storage);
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

        $this->git->runGit(['checkout', '-b', 'feat/psalm-debt']);
        file_put_contents($psalmBaseline, "<files><file src=\"src/Alpha.php\"><MixedAssignment><code>\$a</code><code>\$b</code><code>\$c</code></MixedAssignment></file></files>\n");

        $compareTester = TestContainerFactory::createCommandTester('compare', $storage);
        self::assertSame(Command::SUCCESS, $compareTester->execute([
            '--phpstan-baseline' => [$phpstanBaseline],
            '--psalm-baseline' => [$psalmBaseline, $psalmExtra],
            '--base' => 'main',
            '--workspace' => $this->git->repoDir,
            '--no-fetch' => true,
            '--format' => 'markdown',
            '--max-debt' => '8',
            '--max-debt-increase' => '2',
        ]));
        self::assertStringContainsString('| 🧱 Baseline Debt | 6 | 8 (phpstan: 4, psalm: 4) | 🔴 **+2** |', $compareTester->getDisplay());

        self::assertSame(Command::FAILURE, $compareTester->execute([
            '--psalm-baseline' => [$psalmBaseline, $psalmExtra],
            '--base' => 'main',
            '--workspace' => $this->git->repoDir,
            '--no-fetch' => true,
            '--max-debt-increase' => '1',
        ]));
        self::assertStringContainsString('Baseline debt increased by 2', $compareTester->getDisplay());
    }

    public function testCompareDeptracBaselineAndMultiToolMerging(): void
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

        $this->git->runGit(['checkout', '-b', 'feat/deptrac-debt']);
        file_put_contents($deptracBaseline, "deptrac:\n  skip_violations:\n    App\\Alpha:\n      - App\\Beta\n      - App\\Gamma\n");

        $compareTester = TestContainerFactory::createCommandTester('compare', $storage);
        self::assertSame(Command::SUCCESS, $compareTester->execute([
            '--phpstan-baseline' => [$phpstanBaseline],
            '--deptrac-baseline' => [$deptracBaseline],
            '--source' => [$this->git->repoDir . '/src'],
            '--base' => 'main',
            '--workspace' => $this->git->repoDir,
            '--no-fetch' => true,
            '--format' => 'markdown',
            '--max-debt' => '4',
            '--max-debt-increase' => '1',
        ]));
        self::assertStringContainsString('| 🧱 Baseline Debt | 3 | 4 (deptrac: 2, phpstan: 2) | 🔴 **+1** |', $compareTester->getDisplay());
        self::assertStringContainsString('| `App\\Alpha` |', $compareTester->getDisplay());
    }
}
