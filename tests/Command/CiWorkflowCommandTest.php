<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Command;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Sebb\QualityNotes\Ci\CiHttpClient;
use Sebb\QualityNotes\Git\GitRemoteAuth;
use Sebb\QualityNotes\Tests\Support\CloverXmlBuilder;
use Sebb\QualityNotes\Tests\Support\EnvGuard;
use Sebb\QualityNotes\Tests\Support\FakeCiHttpClient;
use Sebb\QualityNotes\Tests\Support\GitRepository;
use Sebb\QualityNotes\Tests\Support\TestContainerFactory;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\HttpClient\Response\MockResponse;

final class CiWorkflowCommandTest extends TestCase
{
    private GitRepository $git;
    private EnvGuard $env;

    protected function setUp(): void
    {
        $this->git = GitRepository::create('quality-notes-ci-workflow', withRemote: true);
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

    public function testGitLabMergeRequestAutoFetchesBaseBranchAndPostsStickyComment(): void
    {
        $this->git->commitFile('Sample.php', "<?php\ndeclare(strict_types=1);\nfinal class Sample { public function run(): int { return 1; } }\n", 'Initial commit');
        $this->git->runGit(['push', '-u', 'origin', 'main']);

        $baseClover = $this->git->repoDir . '/base-coverage.xml';
        file_put_contents($baseClover, CloverXmlBuilder::simple($this->git->repoDir, 100, 80));

        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        $recordTester = TestContainerFactory::createCommandTester('record', $storage);
        self::assertSame(Command::SUCCESS, $recordTester->execute([
            '--clover' => $baseClover,
            '--source' => [$this->git->repoDir . '/Sample.php'],
            '--workspace' => $this->git->repoDir,
            '--push' => true,
        ]));

        // Simulate a shallow/branch-only GitLab MR checkout in a separate clone
        $mrClone = $this->git->createClone('mr-clone');
        $this->git->runGit(['checkout', 'main'], $mrClone);
        $this->git->runGit(['checkout', '-b', 'feat/mr-change'], $mrClone);
        $this->git->commitFile(
            'Sample.php',
            "<?php\ndeclare(strict_types=1);\nfinal class Sample { public function run(): int { return 2; } }\n",
            'MR change',
            cwd: $mrClone,
        );
        $this->git->runGit(['update-ref', '-d', 'refs/remotes/origin/main'], $mrClone);
        $this->git->runGit(['update-ref', '-d', 'refs/notes/quality'], $mrClone);

        $mrClover = $mrClone . '/coverage.xml';
        file_put_contents($mrClover, CloverXmlBuilder::simple($mrClone, 100, 85));

        $calls = FakeCiHttpClient::newCallLog();
        $http = FakeCiHttpClient::create([
            new MockResponse('{"id":17}', ['http_code' => 200]),
            new MockResponse('[]', ['http_code' => 200]),
            new MockResponse('{"id":501}', ['http_code' => 201]),
        ], $calls);

        $this->env->set([
            'GITLAB_CI' => 'true',
            'CI_DEFAULT_BRANCH' => 'main',
            'CI_MERGE_REQUEST_TARGET_BRANCH_NAME' => 'main',
            'CI_MERGE_REQUEST_IID' => '15',
            'CI_COMMIT_BRANCH' => 'feat/mr-change',
            'CI_API_V4_URL' => 'https://gitlab.example.com/api/v4',
            'CI_PROJECT_ID' => '42',
            'GITLAB_TOKEN' => 'glpat-mr-token',
        ]);

        $ciStorage = TestContainerFactory::createStorage($mrClone);
        $ciTester = TestContainerFactory::createCommandTester('ci', $ciStorage, [
            CiHttpClient::class => $http,
        ]);

        $exitCode = $ciTester->execute([
            '--clover' => $mrClover,
            '--source' => [$mrClone . '/Sample.php'],
            '--workspace' => $mrClone,
            '--comment' => true,
            '--max-drop' => '0',
        ]);

        $output = $ciTester->getDisplay();
        self::assertSame(Command::SUCCESS, $exitCode, $output);
        self::assertStringContainsString('Test Coverage:', $output);
        self::assertStringContainsString('85.00%', $output);
        self::assertStringContainsString('Posted MR #15 quality comment.', $output);
        self::assertStringNotContainsString('Recorded quality note on commit', $output);
        self::assertNull($ciStorage->readNote('HEAD'));
        self::assertCount(3, $calls);
    }

    /**
     * @return iterable<string, array{bool, bool, bool, bool, bool, string}>
     */
    public static function recordModeReportingFlagCases(): iterable
    {
        yield 'gitlab-codequality' => [true, false, false, false, false, '--gitlab-codequality cannot be used with --mode=record.'];
        yield 'sarif' => [false, true, false, false, false, '--sarif cannot be used with --mode=record.'];
        yield 'markdown-out' => [false, false, true, false, false, '--markdown-out cannot be used with --mode=record.'];
        yield 'comment' => [false, false, false, true, false, '--comment cannot be used with --mode=record.'];
        yield 'github-annotations' => [false, false, false, false, true, '--github-annotations cannot be used with --mode=record.'];
        yield 'all reporting flags' => [
            true,
            true,
            true,
            true,
            true,
            '--gitlab-codequality, --sarif, --markdown-out, --comment, --github-annotations cannot be used with --mode=record.',
        ];
    }

    #[DataProvider('recordModeReportingFlagCases')]
    public function testCiRejectsCompareOnlyReportingFlagsInRecordMode(
        bool $withGitlabCodequality,
        bool $withSarif,
        bool $withMarkdownOut,
        bool $withComment,
        bool $withGithubAnnotations,
        string $expectedError,
    ): void {
        $this->git->commitFile('Sample.php', "<?php\nfinal class Sample {}\n", 'Add Sample');

        $clover = $this->git->repoDir . '/coverage.xml';
        file_put_contents($clover, CloverXmlBuilder::simple($this->git->repoDir, 10, 10));

        $reportPath = $this->git->rootDir . '/record-mode-report.json';
        $sarifPath = $this->git->rootDir . '/record-mode-report.sarif';
        $markdownPath = $this->git->rootDir . '/record-mode-report.md';
        $input = [
            '--clover' => $clover,
            '--workspace' => $this->git->repoDir,
            '--mode' => 'record',
            '--no-fetch' => true,
            '--no-push' => true,
        ];
        if ($withGitlabCodequality) {
            $input['--gitlab-codequality'] = $reportPath;
        }
        if ($withSarif) {
            $input['--sarif'] = $sarifPath;
        }
        if ($withMarkdownOut) {
            $input['--markdown-out'] = $markdownPath;
        }
        if ($withComment) {
            $input['--comment'] = true;
        }
        if ($withGithubAnnotations) {
            $input['--github-annotations'] = true;
        }

        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        $ciTester = TestContainerFactory::createCommandTester('ci', $storage);
        $exitCode = $ciTester->execute($input, ['capture_stderr_separately' => true]);

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertStringContainsString($expectedError, $ciTester->getErrorOutput());
        self::assertFileDoesNotExist($reportPath);
        self::assertFileDoesNotExist($sarifPath);
        self::assertFileDoesNotExist($markdownPath);
        self::assertNull($storage->readNote('HEAD'));
    }

    public function testCiUsesProjectConfigFileAndAllowsRecordModeWhenConfigHasReportOutputs(): void
    {
        $this->git->commitFile('Sample.php', "<?php\nfinal class Sample {}\n", 'Add Sample');
        $this->git->runGit(['push', '-u', 'origin', 'main']);

        $baseClover = $this->git->repoDir . '/coverage.xml';
        file_put_contents($baseClover, CloverXmlBuilder::simple($this->git->repoDir, 100, 90));

        $configFile = $this->git->rootDir . '/ci-config.json';
        file_put_contents($configFile, json_encode([
            'clover' => $baseClover,
            'source' => [$this->git->repoDir . '/Sample.php'],
            'baseBranch' => 'main',
            'gitlabCodequality' => $this->git->rootDir . '/ci-artifacts/gl.json',
            'sarif' => $this->git->rootDir . '/ci-artifacts/quality.sarif',
            'markdownOut' => $this->git->rootDir . '/ci-artifacts/report.md',
            'gates' => [
                'maxDrop' => 0,
            ],
        ], JSON_THROW_ON_ERROR));

        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        $ciTester = TestContainerFactory::createCommandTester('ci', $storage);

        // --mode=record warns when config defines report outputs and writes nothing
        $recordExit = $ciTester->execute([
            '--config' => $configFile,
            '--workspace' => $this->git->repoDir,
            '--mode' => 'record',
            '--no-fetch' => true,
            '--push' => true,
        ], ['capture_stderr_separately' => true]);
        self::assertSame(Command::SUCCESS, $recordExit);
        self::assertStringContainsString('Ignoring configured report output(s) (markdownOut, gitlabCodequality, sarif) in --mode=record.', $ciTester->getErrorOutput());
        self::assertFileDoesNotExist($this->git->rootDir . '/ci-artifacts/gl.json');
        self::assertFileDoesNotExist($this->git->rootDir . '/ci-artifacts/quality.sarif');
        self::assertFileDoesNotExist($this->git->rootDir . '/ci-artifacts/report.md');

        $this->git->runGit(['checkout', '-b', 'feat/ci-config']);
        file_put_contents($baseClover, CloverXmlBuilder::simple($this->git->repoDir, 100, 80));

        // Compare mode reads config gates + report paths
        $failExit = $ciTester->execute([
            '--config' => $configFile,
            '--workspace' => $this->git->repoDir,
            '--mode' => 'compare',
            '--no-fetch' => true,
        ], ['capture_stderr_separately' => true]);
        self::assertSame(Command::FAILURE, $failExit);
        self::assertFileExists($this->git->rootDir . '/ci-artifacts/gl.json');
        self::assertFileExists($this->git->rootDir . '/ci-artifacts/quality.sarif');
        self::assertFileExists($this->git->rootDir . '/ci-artifacts/report.md');

        // CLI --max-drop overrides config
        $passExit = $ciTester->execute([
            '--config' => $configFile,
            '--workspace' => $this->git->repoDir,
            '--mode' => 'compare',
            '--no-fetch' => true,
            '--max-drop' => '20',
        ], ['capture_stderr_separately' => true]);
        self::assertSame(Command::SUCCESS, $passExit);
    }

    public function testGitLabDefaultBranchPushUsesEphemeralAuthorWithoutModifyingGitConfig(): void
    {
        $this->git->commitFile('file.txt', "v1\n", 'First commit');
        $this->git->runGit(['push', '-u', 'origin', 'main']);

        $clover1 = $this->git->repoDir . '/cov1.xml';
        file_put_contents($clover1, CloverXmlBuilder::simple($this->git->repoDir, 100, 80));
        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        $recordTester = TestContainerFactory::createCommandTester('record', $storage);
        self::assertSame(Command::SUCCESS, $recordTester->execute([
            '--clover' => $clover1,
            '--workspace' => $this->git->repoDir,
            '--push' => true,
        ]));

        // Push a second commit from another clone and test in a clone with NO git author configured
        $this->git->commitFile('file.txt', "v2\n", 'Second commit');
        $this->git->runGit(['push', 'origin', 'main']);

        $ciClone = $this->git->createClone('ci-clone');
        $this->git->runGit(['checkout', 'main'], $ciClone);
        $this->git->runGit(['config', '--unset', 'user.name'], $ciClone);
        $this->git->runGit(['config', '--unset', 'user.email'], $ciClone);

        $clover2 = $ciClone . '/cov2.xml';
        file_put_contents($clover2, CloverXmlBuilder::simple($ciClone, 100, 84));

        $this->env->set([
            'GITLAB_CI' => 'true',
            'CI_DEFAULT_BRANCH' => 'main',
            'CI_COMMIT_BRANCH' => 'main',
            'CI_MERGE_REQUEST_IID' => null,
            'CI_JOB_TOKEN' => 'job-token-123',
            'GIT_CONFIG_GLOBAL' => '/dev/null',
            'GIT_CONFIG_SYSTEM' => '/dev/null',
        ]);

        $ciStorage = TestContainerFactory::createStorage($ciClone);
        $ciTester = TestContainerFactory::createCommandTester('ci', $ciStorage);
        $exitCode = $ciTester->execute([
            '--clover' => $clover2,
            '--workspace' => $ciClone,
            '--max-drop' => '0',
        ]);

        $output = $ciTester->getDisplay();
        self::assertSame(Command::SUCCESS, $exitCode, $output);
        self::assertStringContainsString('Recorded quality note on commit', $output);
        self::assertStringContainsString('Pushed refs/notes/quality to origin.', $output);

        // Ensure .git/config in ciClone was NOT mutated
        $localConfig = file_get_contents($ciClone . '/.git/config');
        self::assertIsString($localConfig);
        self::assertStringNotContainsString('gitlab-ci', $localConfig);

        // Verify pushed note is visible on remote via fresh storage fetch
        $storage->fetchNotes();
        $recorded = $storage->readNote('HEAD');
        self::assertNotNull($recorded);
        self::assertNotNull($recorded->coverage);
        self::assertSame(84.0, $recorded->coverage->project->percentage);
    }

    public function testGateFailurePreventsRecordingAndOutputsError(): void
    {
        $this->git->commitFile('file.txt', "v1\n", 'Base commit');
        $this->git->runGit(['push', '-u', 'origin', 'main']);

        $clover1 = $this->git->repoDir . '/cov1.xml';
        file_put_contents($clover1, CloverXmlBuilder::simple($this->git->repoDir, 100, 90));
        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        self::assertSame(Command::SUCCESS, TestContainerFactory::createCommandTester('record', $storage)->execute([
            '--clover' => $clover1,
            '--workspace' => $this->git->repoDir,
            '--push' => true,
        ]));

        $this->git->commitFile('file.txt', "v2\n", 'Regression commit');
        $this->git->runGit(['push', 'origin', 'main']);

        $clover2 = $this->git->repoDir . '/cov2.xml';
        file_put_contents($clover2, CloverXmlBuilder::simple($this->git->repoDir, 100, 70));

        $this->env->set([
            'GITLAB_CI' => 'true',
            'CI_DEFAULT_BRANCH' => 'main',
            'CI_COMMIT_BRANCH' => 'main',
            'CI_MERGE_REQUEST_IID' => null,
        ]);

        $ciTester = TestContainerFactory::createCommandTester('ci', $storage);
        $exitCode = $ciTester->execute([
            '--clover' => $clover2,
            '--workspace' => $this->git->repoDir,
            '--max-drop' => '0',
        ], ['capture_stderr_separately' => true]);

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertStringContainsString('Coverage dropped by 20.00%', $ciTester->getErrorOutput());
        self::assertNull($storage->readNote('HEAD'));
    }

    public function testRecordOnlyAndCompareOnlyModesAndSecretRedaction(): void
    {
        $this->git->commitFile('file.txt', "v1\n", 'Base commit');
        $this->git->runGit(['push', '-u', 'origin', 'main']);

        $clover = $this->git->repoDir . '/cov.xml';
        file_put_contents($clover, CloverXmlBuilder::simple($this->git->repoDir, 100, 91));
        $storage = TestContainerFactory::createStorage($this->git->repoDir);

        $ciTester = TestContainerFactory::createCommandTester('ci', $storage);

        // --mode=record --no-push (with default --fetch) skips gate validation for compare-only flags
        $recordExit = $ciTester->execute([
            '--clover' => $clover,
            '--workspace' => $this->git->repoDir,
            '--mode' => 'record',
            '--no-push' => true,
            '--max-cognitive-complexity' => '10',
        ]);
        self::assertSame(Command::SUCCESS, $recordExit);
        self::assertStringContainsString('Recorded quality note on commit', $ciTester->getDisplay());
        self::assertStringNotContainsString('Pushed refs/notes/quality', $ciTester->getDisplay());

        // --base-branch=refs/heads/main normalizes full ref and resolves baseline
        $fullRefExit = $ciTester->execute([
            '--clover' => $clover,
            '--workspace' => $this->git->repoDir,
            '--mode' => 'compare',
            '--provider' => 'generic',
            '--base-branch' => 'refs/heads/main',
            '--max-drop' => '0',
        ]);
        self::assertSame(Command::SUCCESS, $fullRefExit);
        self::assertStringContainsString('Test Coverage:', $ciTester->getDisplay());

        // Missing base branch MUST fail instead of silently disabling drop gates
        $missingBaseExit = $ciTester->execute([
            '--clover' => $clover,
            '--workspace' => $this->git->repoDir,
            '--mode' => 'compare',
            '--provider' => 'generic',
            '--base-branch' => 'does-not-exist',
            '--max-drop' => '0',
        ], ['capture_stderr_separately' => true]);
        self::assertSame(Command::FAILURE, $missingBaseExit);
        self::assertStringContainsString('Failed to fetch base branch "does-not-exist"', $ciTester->getErrorOutput());

        // --mode=compare with unreachable step summary emits non-fatal warning
        $this->env->set([
            'GITHUB_ACTIONS' => 'true',
            'GITHUB_BASE_REF' => 'main',
            'GITHUB_STEP_SUMMARY' => $this->git->repoDir,
        ]);
        $compareExit = $ciTester->execute([
            '--clover' => $clover,
            '--workspace' => $this->git->repoDir,
            '--mode' => 'compare',
            '--no-fetch' => true,
        ], ['capture_stderr_separately' => true]);
        self::assertSame(Command::SUCCESS, $compareExit);
        self::assertStringContainsString('Test Coverage:', $ciTester->getDisplay());
        self::assertStringContainsString('::warning::Failed to append quality report to step summary', $ciTester->getErrorOutput());
        self::assertStringNotContainsString('Recorded quality note on commit', $ciTester->getDisplay());

        // --markdown-out pointing under an existing regular file fails cleanly
        $blockingFile = $this->git->rootDir . '/not-a-dir';
        file_put_contents($blockingFile, 'x');
        $badMarkdownExit = $ciTester->execute([
            '--clover' => $clover,
            '--workspace' => $this->git->repoDir,
            '--mode' => 'compare',
            '--no-fetch' => true,
            '--markdown-out' => $blockingFile . '/sub/report.md',
        ], ['capture_stderr_separately' => true]);
        self::assertSame(Command::FAILURE, $badMarkdownExit);
        self::assertStringContainsString('Failed to create directory', $ciTester->getErrorOutput());

        // --markdown-out pointing to an existing directory fails on file_put_contents
        $dirWriteExit = $ciTester->execute([
            '--clover' => $clover,
            '--workspace' => $this->git->repoDir,
            '--mode' => 'compare',
            '--no-fetch' => true,
            '--markdown-out' => $this->git->rootDir,
        ], ['capture_stderr_separately' => true]);
        self::assertSame(Command::FAILURE, $dirWriteExit);
        self::assertStringContainsString('Failed to write Markdown report', $ciTester->getErrorOutput());

        // GitNotesStorage remote helpers: getRemoteUrl & valid branch fetch
        self::assertNull($storage->getRemoteUrl('nonexistent-remote'));
        $storage->fetchBranchRef('refs/heads/main', 'origin');

        // Secret redaction in GitNotesStorage::fetchBranchRef & pushNotes failures
        $secret = 'tok+en/123';
        $encodedSecret = rawurlencode($secret);
        $remoteAuth = new GitRemoteAuth(
            remoteUrl: 'https://127.0.0.1:1/' . $encodedSecret . '/repo.git',
            authorizationHeader: 'Basic ' . base64_encode('gitlab-ci-token:' . $secret),
            secretToRedact: $secret,
        );
        try {
            $storage->fetchBranchRef('main', 'origin', $remoteAuth);
            self::fail('Expected fetchBranchRef failure.');
        } catch (RuntimeException $e) {
            self::assertStringNotContainsString($secret, $e->getMessage());
            self::assertStringNotContainsString($encodedSecret, $e->getMessage());
            self::assertStringNotContainsString($remoteAuth->getAuthorizationHeader(), $e->getMessage());
            self::assertStringContainsString('***', $e->getMessage());
        }

        try {
            $storage->pushNotes('quality', 'origin', 1, null, $remoteAuth);
            self::fail('Expected pushNotes failure.');
        } catch (RuntimeException $e) {
            self::assertStringNotContainsString($secret, $e->getMessage());
            self::assertStringNotContainsString($encodedSecret, $e->getMessage());
            self::assertStringNotContainsString($remoteAuth->getAuthorizationHeader(), $e->getMessage());
            self::assertStringContainsString('***', $e->getMessage());
        }
    }
}
