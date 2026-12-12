<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Command;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Sebb\QualityNotes\ApplicationFactory;
use Sebb\QualityNotes\Ci\CiContext;
use Sebb\QualityNotes\Ci\CiContextResolver;
use Sebb\QualityNotes\Ci\CiHttpClient;
use Sebb\QualityNotes\Ci\CommentAction;
use Sebb\QualityNotes\Ci\CommentPublisherInterface;
use Sebb\QualityNotes\Ci\GitHubCommentPublisher;
use Sebb\QualityNotes\Debt\DebtSummary;
use Sebb\QualityNotes\Debt\ToolDebtSummary;
use Sebb\QualityNotes\DependencyInjection\ContainerFactory;
use Sebb\QualityNotes\Git\GitNotesStorageFactoryInterface;
use Sebb\QualityNotes\Snapshot\QualitySnapshot;
use Sebb\QualityNotes\Tests\Support\CloverXmlBuilder;
use Sebb\QualityNotes\Tests\Support\EnvGuard;
use Sebb\QualityNotes\Tests\Support\FakeCiHttpClient;
use Sebb\QualityNotes\Tests\Support\FixedGitNotesStorageFactory;
use Sebb\QualityNotes\Tests\Support\GitRepository;
use Sebb\QualityNotes\Tests\Support\TestContainerFactory;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\HttpClient\Response\MockResponse;

final class CiReportingCommandTest extends TestCase
{
    private GitRepository $git;
    private EnvGuard $env;

    protected function setUp(): void
    {
        $this->git = GitRepository::create('quality-notes-ci-reporting', withRemote: true);
        $this->env = new EnvGuard();
        $this->env->set([
            'GITLAB_CI' => null,
            'CI_DEFAULT_BRANCH' => null,
            'CI_MERGE_REQUEST_TARGET_BRANCH_NAME' => null,
            'CI_MERGE_REQUEST_IID' => null,
            'CI_COMMIT_BRANCH' => null,
            'CI_API_V4_URL' => null,
            'CI_PROJECT_ID' => null,
            'CI_PROJECT_URL' => null,
            'CI_SERVER_HOST' => null,
            'CI_PROJECT_PATH' => null,
            'CI_JOB_URL' => null,
            'CI_JOB_TOKEN' => null,
            'GITLAB_TOKEN' => null,
            'GITHUB_ACTIONS' => null,
            'GITHUB_BASE_REF' => null,
            'GITHUB_EVENT_NAME' => null,
            'GITHUB_REF_NAME' => null,
            'GITHUB_EVENT_PATH' => null,
            'GITHUB_PR_NUMBER' => null,
            'GITHUB_REF' => null,
            'GITHUB_REPOSITORY' => null,
            'GITHUB_API_URL' => null,
            'GITHUB_SERVER_URL' => null,
            'GITHUB_RUN_ID' => null,
            'GITHUB_STEP_SUMMARY' => null,
            'GH_TOKEN' => null,
            'GITHUB_TOKEN' => null,
        ]);
    }

    protected function tearDown(): void
    {
        $this->env->restore();
        $this->git->cleanup();
    }

    public function testGitLabMergeRequestExportsCodeQualityReport(): void
    {
        $this->git->commitFile('Sample.php', "<?php\ndeclare(strict_types=1);\nfinal class Sample { public function run(): int { return 1; } }\n", 'Initial commit');
        $this->git->runGit(['push', '-u', 'origin', 'main']);

        $baseClover = $this->git->repoDir . '/base-coverage.xml';
        file_put_contents($baseClover, CloverXmlBuilder::simple($this->git->repoDir, 100, 90));
        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        self::assertSame(Command::SUCCESS, TestContainerFactory::createCommandTester('record', $storage)->execute([
            '--clover' => $baseClover,
            '--source' => [$this->git->repoDir . '/Sample.php'],
            '--workspace' => $this->git->repoDir,
            '--push' => true,
        ]));

        $this->git->runGit(['checkout', '-b', 'feat/cq']);
        $headClover = $this->git->repoDir . '/head-coverage.xml';
        file_put_contents($headClover, CloverXmlBuilder::simple($this->git->repoDir, 100, 75));

        $this->env->set([
            'GITLAB_CI' => 'true',
            'CI_DEFAULT_BRANCH' => 'main',
            'CI_MERGE_REQUEST_TARGET_BRANCH_NAME' => 'main',
            'CI_MERGE_REQUEST_IID' => '99',
        ]);

        $cqPath = $this->git->rootDir . '/artifacts/gl-code-quality-report.json';
        $ciTester = TestContainerFactory::createCommandTester('ci', $storage);
        $exitCode = $ciTester->execute([
            '--clover' => $headClover,
            '--source' => [$this->git->repoDir . '/Sample.php'],
            '--workspace' => $this->git->repoDir,
            '--no-fetch' => true,
            '--max-drop' => '0',
            '--gitlab-codequality' => $cqPath,
        ], ['capture_stderr_separately' => true]);

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertFileExists($cqPath);
        /** @var list<array{check_name: string, severity: string, location: array{path: string, lines: array{begin: int}}}> $decoded */
        $decoded = json_decode((string) file_get_contents($cqPath), true, 512, JSON_THROW_ON_ERROR);
        self::assertCount(1, $decoded);
        self::assertSame('quality-notes/coverage-regression', $decoded[0]['check_name']);
        self::assertSame('major', $decoded[0]['severity']);
        self::assertSame('Sample.php', $decoded[0]['location']['path']);
        self::assertSame(3, $decoded[0]['location']['lines']['begin']);
    }

    public function testCiWarnsWhenGitLabCodeQualitySkipsNonRelativePaths(): void
    {
        $this->git->commitFile('README.md', "# Demo\n", 'Initial commit');
        $this->git->runGit(['push', '-u', 'origin', 'main']);

        $this->git->runGit(['checkout', '-b', 'feat/outside-ci']);
        $outsideClover = $this->git->rootDir . '/outside-ci-clover.xml';
        file_put_contents($outsideClover, <<<'XML'
        <?xml version="1.0" encoding="UTF-8"?>
        <coverage generated="1700000000">
          <project timestamp="1700000000">
            <file name="/outside/Outside.php">
              <class name="App\Outside" namespace="App">
                <metrics statements="10" coveredstatements="0"/>
              </class>
              <line num="5" type="method" name="run" complexity="6" crap="42.0" count="0"/>
              <metrics statements="10" coveredstatements="0"/>
            </file>
            <metrics statements="10" coveredstatements="0"/>
          </project>
        </coverage>
        XML);

        $reportPath = $this->git->rootDir . '/outside-ci-report.json';
        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        $ciTester = TestContainerFactory::createCommandTester('ci', $storage);
        $exitCode = $ciTester->execute([
            '--clover' => $outsideClover,
            '--workspace' => $this->git->repoDir,
            '--mode' => 'compare',
            '--no-fetch' => true,
            '--gitlab-codequality' => $reportPath,
        ], ['capture_stderr_separately' => true]);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertSame("[]\n", file_get_contents($reportPath));
        self::assertStringContainsString('Warning: Skipped 1 GitLab Code Quality finding(s) with non-repository-relative paths', $ciTester->getErrorOutput());
    }

    public function testGitHubPullRequestWritesMarkdownStepSummaryAndUpdatesComment(): void
    {
        $this->git->commitFile('file.txt', "v1\n", 'Base commit');
        $this->git->runGit(['push', '-u', 'origin', 'main']);

        $this->git->runGit(['checkout', '-b', 'feat/gh-pr']);
        $this->git->commitFile('file.txt', "v2\n", 'PR commit');

        $clover = $this->git->repoDir . '/cov.xml';
        file_put_contents($clover, CloverXmlBuilder::simple($this->git->repoDir, 100, 88));
        $stepSummary = $this->git->rootDir . '/summary/step-summary.md';
        $markdownOut = $this->git->rootDir . '/reports/quality.md';

        $calls = FakeCiHttpClient::newCallLog();
        $http = FakeCiHttpClient::create([
            new MockResponse('{"login":"github-actions[bot]"}', ['http_code' => 200]),
            new MockResponse(json_encode([
                ['id' => 301, 'user' => ['login' => 'github-actions[bot]', 'type' => 'Bot'], 'body' => CommentPublisherInterface::MARKER . "\nold"],
            ], JSON_THROW_ON_ERROR), ['http_code' => 200]),
            new MockResponse('{"id":301}', ['http_code' => 200]),
        ], $calls);

        $this->env->set([
            'GITHUB_ACTIONS' => 'true',
            'GITHUB_BASE_REF' => 'main',
            'GITHUB_PR_NUMBER' => '19',
            'GITHUB_REPOSITORY' => 'sebb/quality-notes',
            'GITHUB_STEP_SUMMARY' => $stepSummary,
            'GH_TOKEN' => 'ghp-token',
        ]);

        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        $ciTester = TestContainerFactory::createCommandTester('ci', $storage, [
            CiHttpClient::class => $http,
        ]);

        $exitCode = $ciTester->execute([
            '--clover' => $clover,
            '--workspace' => $this->git->repoDir,
            '--comment' => true,
            '--markdown-out' => $markdownOut,
        ]);

        $output = $ciTester->getDisplay();
        self::assertSame(Command::SUCCESS, $exitCode, $output);
        self::assertStringContainsString('Updated PR #19 quality comment.', $output);
        self::assertFileExists($markdownOut);
        self::assertFileExists($stepSummary);
        self::assertStringContainsString('Test Coverage: 88.00%', (string) file_get_contents($markdownOut));
        self::assertStringContainsString('Test Coverage: 88.00%', (string) file_get_contents($stepSummary));
    }

    public function testCommentFailuresEmitNonFatalWarningsOnGitLabAndGitHub(): void
    {
        $this->git->commitFile('file.txt', "v1\n", 'Base commit');
        $this->git->runGit(['push', '-u', 'origin', 'main']);

        $clover = $this->git->repoDir . '/cov.xml';
        file_put_contents($clover, CloverXmlBuilder::simple($this->git->repoDir, 100, 88));
        $storage = TestContainerFactory::createStorage($this->git->repoDir);

        // GitLab missing token -> <comment>Warning: ...</comment>
        $this->env->set([
            'GITLAB_CI' => 'true',
            'CI_DEFAULT_BRANCH' => 'main',
            'CI_MERGE_REQUEST_TARGET_BRANCH_NAME' => 'main',
            'CI_MERGE_REQUEST_IID' => '21',
            'CI_API_V4_URL' => 'https://gitlab.example.com/api/v4',
            'CI_PROJECT_ID' => '42',
            'GITLAB_TOKEN' => null,
        ]);

        $gitLabTester = TestContainerFactory::createCommandTester('ci', $storage);
        $exitGitLab = $gitLabTester->execute([
            '--clover' => $clover,
            '--workspace' => $this->git->repoDir,
            '--comment' => true,
            '--no-fetch' => true,
        ], ['capture_stderr_separately' => true]);

        self::assertSame(Command::SUCCESS, $exitGitLab);
        self::assertStringContainsString('Warning: Missing GITLAB_TOKEN', $gitLabTester->getErrorOutput());

        // GitHub publisher exception -> ::warning::...
        $failingPublisher = new class implements CommentPublisherInterface {
            public function publish(CiContext $context, string $markdownReport): CommentAction
            {
                throw new RuntimeException('API unavailable');
            }
        };

        $this->env->set([
            'GITLAB_CI' => null,
            'GITHUB_ACTIONS' => 'true',
            'GITHUB_BASE_REF' => 'main',
            'GITHUB_PR_NUMBER' => '22',
            'GITHUB_REPOSITORY' => 'sebb/quality-notes',
            'GH_TOKEN' => 'ghp-token',
        ]);

        $gitHubTester = TestContainerFactory::createCommandTester('ci', $storage, [
            GitHubCommentPublisher::class => $failingPublisher,
        ]);
        $exitGitHub = $gitHubTester->execute([
            '--clover' => $clover,
            '--workspace' => $this->git->repoDir,
            '--comment' => true,
            '--no-fetch' => true,
        ], ['capture_stderr_separately' => true]);

        self::assertSame(Command::SUCCESS, $exitGitHub);
        self::assertStringContainsString('::warning::API unavailable', $gitHubTester->getErrorOutput());

        $builder = ContainerFactory::createBuilder();
        $builder->removeDefinition(GitHubCommentPublisher::class);
        $builder->removeAlias(GitNotesStorageFactoryInterface::class);
        $builder->setDefinition(
            GitNotesStorageFactoryInterface::class,
            (new Definition(FixedGitNotesStorageFactory::class))->setSynthetic(true)->setPublic(true),
        );
        $builder->compile();
        $builder->set(GitNotesStorageFactoryInterface::class, new FixedGitNotesStorageFactory($storage));

        $missingPublisherTester = new CommandTester(ApplicationFactory::create('test', $builder)->find('ci'));
        $exitMissingPublisher = $missingPublisherTester->execute([
            '--clover' => $clover,
            '--workspace' => $this->git->repoDir,
            '--comment' => true,
            '--no-fetch' => true,
        ], ['capture_stderr_separately' => true]);

        self::assertSame(Command::SUCCESS, $exitMissingPublisher);
        self::assertStringContainsString('::warning::No comment publisher is configured for CI provider "github".', $missingPublisherTester->getErrorOutput());

        // Generic provider with --comment -> warning / validation
        $this->env->set([
            'GITHUB_ACTIONS' => null,
        ]);
        $genericTester = TestContainerFactory::createCommandTester('ci', $storage, [
            CiContextResolver::class => new CiContextResolver(),
        ]);
        $invalidExit = $genericTester->execute([
            '--workspace' => $this->git->repoDir,
            '--max-drop' => '0',
            '--source' => [$this->git->repoDir],
        ], ['capture_stderr_separately' => true]);
        self::assertSame(Command::FAILURE, $invalidExit);
        self::assertStringContainsString('require --clover', $genericTester->getErrorOutput());
    }

    public function testCiEnforcesMaxMixedTypesIncreaseGate(): void
    {
        $this->git->commitFile('src/Service.php', "<?php\nnamespace App;\nfinal class Service { public function f(mixed \$a): int { return 1; } }\n", 'Base commit');
        $this->git->runGit(['push', '-u', 'origin', 'main']);

        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        self::assertSame(Command::SUCCESS, TestContainerFactory::createCommandTester('record', $storage)->execute([
            '--source' => ['src'],
            '--workspace' => $this->git->repoDir,
            '--push' => true,
        ]));

        $this->git->runGit(['checkout', '-b', 'feature/mixed-regression']);
        $this->git->commitFile('src/Service.php', "<?php\nnamespace App;\nfinal class Service { public function f(mixed \$a, mixed \$b): mixed { return \$a; } }\n", 'Add mixed types');

        $this->env->set([
            'GITHUB_ACTIONS' => 'true',
            'GITHUB_BASE_REF' => 'main',
            'GITHUB_EVENT_NAME' => 'pull_request',
        ]);

        $ciTester = TestContainerFactory::createCommandTester('ci', $storage);
        $exitCode = $ciTester->execute([
            '--source' => ['src'],
            '--workspace' => $this->git->repoDir,
            '--max-mixed-types-increase' => '0',
            '--no-fetch' => true,
            '--no-push' => true,
        ]);

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertStringContainsString('Mixed type declarations increased by 2 (from 1 to 3)', $ciTester->getDisplay());

        // Legacy baseline note without "mixed" skips --max-mixed-types-increase with a GitHub warning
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
                    'App\\Service' => ['typed' => 2, 'total' => 2, 'percentage' => 100.0],
                ],
            ],
        ], JSON_THROW_ON_ERROR);
        $this->git->runGit(['notes', '--ref=quality', 'add', '-f', '-m', $legacyNote, 'origin/main']);

        $legacyExitCode = $ciTester->execute([
            '--source' => ['src'],
            '--workspace' => $this->git->repoDir,
            '--max-mixed-types-increase' => '0',
            '--no-fetch' => true,
            '--no-push' => true,
        ]);

        self::assertSame(Command::SUCCESS, $legacyExitCode);
        self::assertStringContainsString('::warning::Skipping --max-mixed-types-increase because the baseline quality note predates mixed-type tracking.', $ciTester->getDisplay());
    }

    public function testGitHubPullRequestEmitsAnnotationsEvenWhenGateFails(): void
    {
        $this->git->commitFile('Sample.php', "<?php\ndeclare(strict_types=1);\nfinal class Sample {\n    public function run(): int { return 1; }\n}\n", 'Initial commit');
        $this->git->runGit(['push', '-u', 'origin', 'main']);

        $baseClover = $this->git->repoDir . '/base-coverage.xml';
        file_put_contents($baseClover, CloverXmlBuilder::simple($this->git->repoDir, 100, 90));
        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        self::assertSame(Command::SUCCESS, TestContainerFactory::createCommandTester('record', $storage)->execute([
            '--clover' => $baseClover,
            '--source' => [$this->git->repoDir . '/Sample.php'],
            '--workspace' => $this->git->repoDir,
            '--push' => true,
        ]));

        $this->git->runGit(['checkout', '-b', 'feat/gh-annotations']);
        $headClover = $this->git->repoDir . '/head-coverage.xml';
        file_put_contents($headClover, CloverXmlBuilder::withCrap(
            $this->git->repoDir,
            100,
            75,
            72.0,
            'Sample.php',
            'Sample',
            null,
            'run',
            4,
            10,
        ));

        $this->env->set([
            'GITHUB_ACTIONS' => 'true',
            'GITHUB_BASE_REF' => 'main',
            'GITHUB_EVENT_NAME' => 'pull_request',
        ]);

        $ciTester = TestContainerFactory::createCommandTester('ci', $storage);
        $exitCode = $ciTester->execute([
            '--clover' => $headClover,
            '--source' => [$this->git->repoDir . '/Sample.php'],
            '--workspace' => $this->git->repoDir,
            '--no-fetch' => true,
            '--max-drop' => '0',
            '--github-annotations' => true,
        ], ['capture_stderr_separately' => true]);

        self::assertSame(Command::FAILURE, $exitCode);
        $stdout = $ciTester->getDisplay();
        self::assertStringContainsString('::error file=Sample.php,line=4,title=CRAP index hotspot::', $stdout);
        self::assertStringContainsString('::warning file=Sample.php,line=3,title=Coverage regression::', $stdout);
        self::assertStringContainsString('15.00%25', $stdout);
    }

    public function testCiWarnsAndSkipsGitHubAnnotationsOnNonGitHubProvider(): void
    {
        $this->git->commitFile('Sample.php', "<?php\nfinal class Sample {}\n", 'Initial commit');
        $this->git->runGit(['push', '-u', 'origin', 'main']);

        $clover = $this->git->repoDir . '/coverage.xml';
        file_put_contents($clover, CloverXmlBuilder::simple($this->git->repoDir, 10, 10));

        $this->env->set([
            'GITLAB_CI' => 'true',
            'CI_DEFAULT_BRANCH' => 'main',
            'CI_MERGE_REQUEST_TARGET_BRANCH_NAME' => 'main',
            'CI_MERGE_REQUEST_IID' => '7',
        ]);

        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        $ciTester = TestContainerFactory::createCommandTester('ci', $storage);
        $exitCode = $ciTester->execute([
            '--clover' => $clover,
            '--workspace' => $this->git->repoDir,
            '--no-fetch' => true,
            '--github-annotations' => true,
        ], ['capture_stderr_separately' => true]);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertStringContainsString('Warning: Skipping --github-annotations because CI provider is "gitlab" (expected "github").', $ciTester->getErrorOutput());
        self::assertStringNotContainsString('::warning', $ciTester->getDisplay());
        self::assertStringNotContainsString('::error', $ciTester->getDisplay());
    }

    public function testCiWarnsWhenGitHubAnnotationsSkipsNonRelativePathsAndEscapesWarnings(): void
    {
        $this->git->commitFile('README.md', "# Demo\n", 'Initial commit');
        $this->git->runGit(['push', '-u', 'origin', 'main']);

        $this->git->runGit(['checkout', '-b', 'feat/outside-gh']);
        $outsideClover = $this->git->rootDir . '/outside-gh-clover.xml';
        file_put_contents($outsideClover, <<<'XML'
        <?xml version="1.0" encoding="UTF-8"?>
        <coverage generated="1700000000">
          <project timestamp="1700000000">
            <file name="/outside/Outside.php">
              <class name="App\Outside" namespace="App">
                <metrics statements="10" coveredstatements="0"/>
              </class>
              <line num="5" type="method" name="run" complexity="6" crap="42.0" count="0"/>
              <metrics statements="10" coveredstatements="0"/>
            </file>
            <metrics statements="10" coveredstatements="0"/>
          </project>
        </coverage>
        XML);

        $badSummaryDir = $this->git->rootDir . "/100%dir\nline2";
        mkdir($badSummaryDir, 0777, true);

        $this->env->set([
            'GITHUB_ACTIONS' => 'true',
            'GITHUB_BASE_REF' => 'main',
            'GITHUB_EVENT_NAME' => 'pull_request',
            'GITHUB_STEP_SUMMARY' => $badSummaryDir,
        ]);

        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        $ciTester = TestContainerFactory::createCommandTester('ci', $storage);
        $exitCode = $ciTester->execute([
            '--clover' => $outsideClover,
            '--workspace' => $this->git->repoDir,
            '--mode' => 'compare',
            '--no-fetch' => true,
            '--github-annotations' => true,
        ], ['capture_stderr_separately' => true]);

        self::assertSame(Command::SUCCESS, $exitCode);
        $stderr = $ciTester->getErrorOutput();
        self::assertStringContainsString('::warning::Skipped 1 GitHub Actions annotation(s) with non-repository-relative paths (check --workspace or --clover-root).', $stderr);
        self::assertStringContainsString('::warning::Failed to append quality report to step summary', $stderr);
        self::assertStringContainsString('100%25dir%0Aline2', $stderr);
    }

    public function testCiWritesSarifBeforeQualityGateFailureAndEmitsSkippedWarningBeforeGitHubAnnotations(): void
    {
        $sourceFile = $this->git->repoDir . '/src/Sample.php';
        $this->git->commitFile('src/Sample.php', "<?php\nnamespace App;\nfinal class Sample {}\n", 'Add Sample');
        $this->git->runGit(['push', '-u', 'origin', 'main']);

        $baseClover = $this->git->repoDir . '/coverage.xml';
        file_put_contents($baseClover, CloverXmlBuilder::simple($this->git->repoDir, 20, 18));

        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        self::assertSame(Command::SUCCESS, TestContainerFactory::createCommandTester('record', $storage)->execute([
            '--clover' => $baseClover,
            '--source' => [$sourceFile],
            '--workspace' => $this->git->repoDir,
        ]));

        $this->git->runGit(['checkout', '-b', 'feat/sarif-github']);
        $headClover = $this->git->repoDir . '/head-clover.xml';
        file_put_contents($headClover, <<<XML
        <?xml version="1.0" encoding="UTF-8"?>
        <coverage generated="1700000000">
          <project timestamp="1700000000">
            <file name="{$sourceFile}">
              <class name="App\\Sample" namespace="App">
                <metrics statements="20" coveredstatements="0"/>
              </class>
              <line num="3" type="method" name="run" complexity="2" crap="2.5" count="0"/>
              <metrics statements="20" coveredstatements="0"/>
            </file>
            <file name="/outside/Outside.php">
              <class name="App\\Outside" namespace="App">
                <metrics statements="10" coveredstatements="0"/>
              </class>
              <line num="5" type="method" name="run" complexity="6" crap="42.0" count="0"/>
              <metrics statements="10" coveredstatements="0"/>
            </file>
            <metrics statements="30" coveredstatements="10"/>
          </project>
        </coverage>
        XML);

        $this->env->set([
            'GITHUB_ACTIONS' => 'true',
            'GITHUB_BASE_REF' => 'main',
            'GITHUB_EVENT_NAME' => 'pull_request',
        ]);

        $sarifPath = $this->git->rootDir . '/ci-out/quality-notes.sarif';
        $ciTester = TestContainerFactory::createCommandTester('ci', $storage);
        $exitCode = $ciTester->execute([
            '--clover' => $headClover,
            '--source' => [$sourceFile],
            '--workspace' => $this->git->repoDir,
            '--mode' => 'compare',
            '--no-fetch' => true,
            '--max-drop' => '0',
            '--sarif' => $sarifPath,
            '--github-annotations' => true,
        ], ['capture_stderr_separately' => false]);

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertFileExists($sarifPath);

        /** @var array{version: string, runs: list<array{results: list<array{ruleId: string}>}>} $sarifDecoded */
        $sarifDecoded = json_decode((string) file_get_contents($sarifPath), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('2.1.0', $sarifDecoded['version']);
        self::assertNotEmpty($sarifDecoded['runs'][0]['results']);

        $combinedOutput = $ciTester->getDisplay();
        $sarifWarningPos = strpos($combinedOutput, '::warning::Skipped 2 SARIF finding(s) with non-repository-relative paths');
        $annotationWarningPos = strpos($combinedOutput, '::warning::Skipped 2 GitHub Actions annotation(s) with non-repository-relative paths');
        $annotationPos = strpos($combinedOutput, '::warning file=src/Sample.php');
        self::assertNotFalse($sarifWarningPos);
        self::assertNotFalse($annotationWarningPos);
        self::assertNotFalse($annotationPos);
        self::assertLessThan($annotationWarningPos, $sarifWarningPos);
        self::assertLessThan($annotationPos, $sarifWarningPos);
    }

    public function testCiPhpStanBaselineEmitsFindingsAnnotationsAndEnforcesGates(): void
    {
        mkdir($this->git->repoDir . '/src', 0777, true);
        file_put_contents($this->git->repoDir . '/src/Alpha.php', "<?php\nfinal class Alpha {}\n");
        $baselinePath = $this->git->repoDir . '/phpstan-baseline.neon';
        file_put_contents($baselinePath, "parameters:\n    ignoreErrors:\n        - { message: '#a#', count: 2, path: src/Alpha.php }\n");
        $this->git->runGit(['add', '.']);
        $this->git->runGit(['commit', '-m', 'Initial commit']);
        $this->git->runGit(['push', '-u', 'origin', 'main']);

        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        self::assertSame(Command::SUCCESS, TestContainerFactory::createCommandTester('record', $storage)->execute([
            '--phpstan-baseline' => [$baselinePath],
            '--workspace' => $this->git->repoDir,
            '--push' => true,
        ]));

        $this->git->runGit(['checkout', '-b', 'feat/debt-ci']);
        file_put_contents($baselinePath, "parameters:\n    ignoreErrors:\n        - { message: '#a#', count: 4, path: src/Alpha.php }\n        - { message: '#b#', count: 5, path: src/NewLegacy.php }\n");

        $glPath = $this->git->repoDir . '/gl-code-quality.json';
        $this->env->set([
            'GITHUB_ACTIONS' => 'true',
            'GITHUB_BASE_REF' => 'main',
            'GITHUB_EVENT_NAME' => 'pull_request',
        ]);

        $ciTester = TestContainerFactory::createCommandTester('ci', $storage);
        $exitCode = $ciTester->execute([
            '--phpstan-baseline' => [$baselinePath],
            '--workspace' => $this->git->repoDir,
            '--no-fetch' => true,
            '--gitlab-codequality' => $glPath,
            '--github-annotations' => true,
            '--max-debt-increase' => '0',
        ], ['capture_stderr_separately' => true]);

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertStringContainsString('Baseline debt increased by 7', $ciTester->getErrorOutput());
        self::assertStringContainsString('::warning file=src/Alpha.php,line=1,title=Baseline debt increase::', $ciTester->getDisplay());
        self::assertStringContainsString('::warning file=src/NewLegacy.php,line=1,title=Baseline debt increase::', $ciTester->getDisplay());

        $glJson = file_get_contents($glPath);
        self::assertIsString($glJson);
        self::assertStringContainsString('quality-notes/baseline-debt-increase', $glJson);

        // Missing baseline fails fast in ci
        self::assertSame(Command::FAILURE, $ciTester->execute([
            '--phpstan-baseline' => [$this->git->repoDir . '/missing.neon'],
            '--workspace' => $this->git->repoDir,
            '--no-fetch' => true,
        ]));
        self::assertStringContainsString('does not exist or is not readable', $ciTester->getDisplay());

        // Disjoint tool in base note triggers visible GitHub ::warning:: for --max-debt-increase
        $storage->recordNote(new QualitySnapshot(
            debt: new DebtSummary(tools: ['psalm' => new ToolDebtSummary(total: 3)]),
        ), 'main');
        $this->git->runGit(['notes', '--ref=quality', 'add', '-f', '-m', json_encode([
            'version' => 1,
            'debt' => ['total' => 3, 'tools' => ['psalm' => ['total' => 3, 'items' => []]]],
        ], JSON_THROW_ON_ERROR), 'main']);

        self::assertSame(Command::SUCCESS, $ciTester->execute([
            '--phpstan-baseline' => [$baselinePath],
            '--workspace' => $this->git->repoDir,
            '--no-fetch' => true,
            '--max-debt-increase' => '0',
        ], ['capture_stderr_separately' => true]));
        self::assertStringContainsString('::warning::Skipping --max-debt-increase because no comparable baseline debt note was found.', $ciTester->getErrorOutput());
    }

    public function testCiPsalmAndMultiToolBaselineEmitsFindingsAndMergesSeparateJobs(): void
    {
        mkdir($this->git->repoDir . '/src', 0777, true);
        file_put_contents($this->git->repoDir . '/src/Alpha.php', "<?php\nfinal class Alpha {}\n");
        $phpstanPath = $this->git->repoDir . '/phpstan-baseline.neon';
        $psalmPath = $this->git->repoDir . '/psalm-baseline.xml';
        file_put_contents($phpstanPath, "parameters:\n    ignoreErrors:\n        - { message: '#a#', count: 2, path: src/Alpha.php }\n");
        file_put_contents($psalmPath, "<files><file src=\"src/Alpha.php\"><MixedAssignment><code>\$a</code></MixedAssignment></file></files>\n");
        $this->git->runGit(['add', '.']);
        $this->git->runGit(['commit', '-m', 'Initial commit']);
        $this->git->runGit(['push', '-u', 'origin', 'main']);

        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        $ciTester = TestContainerFactory::createCommandTester('ci', $storage);

        // Missing Psalm baseline fails fast in ci
        self::assertSame(Command::FAILURE, $ciTester->execute([
            '--psalm-baseline' => [$this->git->repoDir . '/missing-psalm.xml'],
            '--workspace' => $this->git->repoDir,
            '--no-fetch' => true,
        ]));
        self::assertStringContainsString('does not exist or is not readable', $ciTester->getDisplay());

        // Simulate separate CI jobs on main recording phpstan then psalm
        self::assertSame(Command::SUCCESS, $ciTester->execute([
            '--mode' => 'record',
            '--phpstan-baseline' => [$phpstanPath],
            '--workspace' => $this->git->repoDir,
            '--push' => true,
        ]));
        self::assertSame(Command::SUCCESS, $ciTester->execute([
            '--mode' => 'record',
            '--psalm-baseline' => [$psalmPath],
            '--workspace' => $this->git->repoDir,
            '--push' => true,
        ]));

        $mainNote = $storage->readNote('HEAD');
        self::assertSame(3, $mainNote?->debt?->total);
        self::assertSame(['phpstan', 'psalm'], array_keys($mainNote->debt->tools));

        $this->git->runGit(['checkout', '-b', 'feat/psalm-ci']);
        file_put_contents($psalmPath, "<files><file src=\"src/Alpha.php\"><MixedAssignment><code>\$a</code><code>\$b</code><code>\$c</code></MixedAssignment></file><file src=\"src/Beta.php\"><UnusedVariable occurrences=\"5\"/></file></files>\n");

        $glPath = $this->git->repoDir . '/gl-psalm-quality.json';
        $sarifPath = $this->git->repoDir . '/psalm.sarif';
        $this->env->set([
            'GITHUB_ACTIONS' => 'true',
            'GITHUB_BASE_REF' => 'main',
            'GITHUB_EVENT_NAME' => 'pull_request',
        ]);

        $exitCode = $ciTester->execute([
            '--phpstan-baseline' => [$phpstanPath],
            '--psalm-baseline' => [$psalmPath],
            '--workspace' => $this->git->repoDir,
            '--no-fetch' => true,
            '--gitlab-codequality' => $glPath,
            '--sarif' => $sarifPath,
            '--github-annotations' => true,
            '--max-debt-increase' => '0',
        ], ['capture_stderr_separately' => true]);

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertStringContainsString('Baseline debt increased by 7', $ciTester->getErrorOutput());
        self::assertStringContainsString('::warning file=src/Alpha.php,line=1,title=Baseline debt increase::', $ciTester->getDisplay());
        self::assertStringContainsString('::warning file=src/Beta.php,line=1,title=Baseline debt increase::', $ciTester->getDisplay());

        $glJson = file_get_contents($glPath);
        $sarifJson = file_get_contents($sarifPath);
        self::assertIsString($glJson);
        self::assertIsString($sarifJson);
        self::assertStringContainsString('quality-notes/baseline-debt-increase', $glJson);
        self::assertStringContainsString('quality-notes/baseline-debt-increase', $sarifJson);
    }

    public function testCiDeptracOnlyAndWithSourceHandlesFqcnLocationsAndFindings(): void
    {
        mkdir($this->git->repoDir . '/src', 0777, true);
        file_put_contents($this->git->repoDir . '/src/Alpha.php', "<?php\n\nnamespace App;\n\nfinal class Alpha\n{\n    public function run(): void {}\n}\n");
        $deptracPath = $this->git->repoDir . '/deptrac.baseline.yaml';
        file_put_contents($deptracPath, "deptrac:\n  skip_violations:\n    App\\Alpha:\n      - App\\Beta\n");
        $this->git->runGit(['add', '.']);
        $this->git->runGit(['commit', '-m', 'Initial commit']);
        $this->git->runGit(['push', '-u', 'origin', 'main']);

        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        $ciTester = TestContainerFactory::createCommandTester('ci', $storage);

        // Missing Deptrac baseline fails fast in ci
        self::assertSame(Command::FAILURE, $ciTester->execute([
            '--deptrac-baseline' => [$this->git->repoDir . '/missing-deptrac.yaml'],
            '--workspace' => $this->git->repoDir,
            '--no-fetch' => true,
        ]));
        self::assertStringContainsString('does not exist or is not readable', $ciTester->getDisplay());

        // Record baseline on main
        self::assertSame(Command::SUCCESS, $ciTester->execute([
            '--mode' => 'record',
            '--deptrac-baseline' => [$deptracPath],
            '--workspace' => $this->git->repoDir,
            '--push' => true,
        ]));

        $this->git->runGit(['checkout', '-b', 'feat/deptrac-ci']);
        file_put_contents($deptracPath, "deptrac:\n  skip_violations:\n    App\\Alpha:\n      - App\\Beta\n      - App\\Gamma\n");

        $this->env->set([
            'GITHUB_ACTIONS' => 'true',
            'GITHUB_BASE_REF' => 'main',
            'GITHUB_EVENT_NAME' => 'pull_request',
        ]);

        // 1. Deptrac-only (no --source / --clover): skips inline findings with ZERO non-relative-path warnings while enforcing gates
        $glOnlyPath = $this->git->repoDir . '/gl-deptrac-only.json';
        $exitCodeOnly = $ciTester->execute([
            '--deptrac-baseline' => [$deptracPath],
            '--workspace' => $this->git->repoDir,
            '--no-fetch' => true,
            '--gitlab-codequality' => $glOnlyPath,
            '--github-annotations' => true,
            '--max-debt-increase' => '0',
        ], ['capture_stderr_separately' => true]);

        self::assertSame(Command::FAILURE, $exitCodeOnly);
        self::assertStringContainsString('Baseline debt increased by 1', $ciTester->getErrorOutput());
        self::assertStringNotContainsString('non-repository-relative paths', $ciTester->getErrorOutput());
        self::assertStringNotContainsString('::warning file=', $ciTester->getDisplay());
        self::assertSame('[]', trim((string) file_get_contents($glOnlyPath)));

        // 2. Deptrac + --source: resolves App\Alpha to src/Alpha.php line 5 in GitLab Code Quality, SARIF, and GitHub Annotations
        $glSourcePath = $this->git->repoDir . '/gl-deptrac-source.json';
        $sarifSourcePath = $this->git->repoDir . '/deptrac-source.sarif';
        $exitCodeSource = $ciTester->execute([
            '--deptrac-baseline' => [$deptracPath],
            '--source' => [$this->git->repoDir . '/src'],
            '--workspace' => $this->git->repoDir,
            '--no-fetch' => true,
            '--gitlab-codequality' => $glSourcePath,
            '--sarif' => $sarifSourcePath,
            '--github-annotations' => true,
            '--max-debt-increase' => '0',
        ], ['capture_stderr_separately' => true]);

        self::assertSame(Command::FAILURE, $exitCodeSource);
        self::assertStringContainsString('::warning file=src/Alpha.php,line=5,title=Baseline debt increase::', $ciTester->getDisplay());
        self::assertStringContainsString('quality-notes/baseline-debt-increase', (string) file_get_contents($glSourcePath));
        self::assertStringContainsString('quality-notes/baseline-debt-increase', (string) file_get_contents($sarifSourcePath));
    }
}
