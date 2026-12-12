<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Git;

use PHPUnit\Framework\TestCase;
use Sebb\QualityNotes\Git\GitAuthor;
use Sebb\QualityNotes\Git\GitProcessRunner;
use Sebb\QualityNotes\Git\GitRemoteAuth;
use Sebb\QualityNotes\Tests\Support\GitRepository;
use Symfony\Component\Process\Process;

final class GitProcessRunnerTest extends TestCase
{
    public function testRunAlwaysEnforcesLcAllC(): void
    {
        $runner = new GitProcessRunner();
        $process = $runner->run(
            ['sh', '-c', 'printf "%s|%s|%s" "$LC_ALL" "$LANG" "$LC_MESSAGES"'],
            ['LC_ALL' => 'fr_FR.UTF-8', 'LANG' => 'fr_FR.UTF-8', 'LC_MESSAGES' => 'fr_FR.UTF-8'],
        );

        self::assertTrue($process->isSuccessful());
        self::assertSame('C|fr_FR.UTF-8|fr_FR.UTF-8', $process->getOutput());
    }

    public function testRedactSecretRedactsAllRepresentationsLongestFirst(): void
    {
        $secret = 'my secret+tok/1';
        $b64 = base64_encode('user:' . $secret);
        $auth = new GitRemoteAuth(
            remoteUrl: 'https://gitlab.example.com/group/project.git',
            authorizationHeader: 'Basic ' . $b64,
            secretToRedact: $secret,
        );

        $runner = new GitProcessRunner();

        $text = implode(' | ', [
            'hdr=Authorization: Basic ' . $b64,
            'token=' . $b64,
            'raw=' . $secret,
            'rawurl=' . rawurlencode($secret),
            'url=' . urlencode($secret),
            'b64=' . base64_encode($secret),
        ]);

        $redacted = $runner->redactSecret($text, $auth);

        self::assertSame('hdr=Authorization: *** | token=*** | raw=*** | rawurl=*** | url=*** | b64=***', $redacted);
        self::assertStringNotContainsString('Basic ', $redacted);
        self::assertStringNotContainsString($b64, $redacted);
        self::assertStringNotContainsString($secret, $redacted);
        self::assertStringNotContainsString(rawurlencode($secret), $redacted);
        self::assertStringNotContainsString(urlencode($secret), $redacted);
        self::assertStringNotContainsString(base64_encode($secret), $redacted);
    }

    public function testRedactSecretHandlesBearerAndNullAuth(): void
    {
        $runner = new GitProcessRunner();
        $auth = new GitRemoteAuth(
            remoteUrl: 'https://gitlab.example.com/group/project.git',
            authorizationHeader: 'Bearer glpat-xyz_123',
            secretToRedact: 'glpat-xyz_123',
        );

        self::assertSame('unchanged', $runner->redactSecret('unchanged', null));
        self::assertSame('unchanged', $runner->redactSecret('unchanged', new GitRemoteAuth('https://example.com/repo.git', '', '')));
        self::assertSame('Authorization: *** and tok=***', $runner->redactSecret('Authorization: Bearer glpat-xyz_123 and tok=glpat-xyz_123', $auth));
    }

    public function testExtractErrorRedactsStderrOrStdout(): void
    {
        $runner = new GitProcessRunner();
        $auth = new GitRemoteAuth(
            remoteUrl: 'https://gitlab.example.com/group/project.git',
            authorizationHeader: 'Bearer top-secret-token',
            secretToRedact: 'top-secret-token',
        );

        $process = new Process(['sh', '-c', 'echo "fatal: failed with Bearer top-secret-token" >&2; exit 1']);
        $process->run();

        self::assertSame('fatal: failed with ***', $runner->extractError($process, $auth));
    }

    public function testAuthorArgsCachesGitConfigLookupsAcrossCalls(): void
    {
        $git = GitRepository::create('quality-notes-runner');

        try {
            // Unset local user.name/user.email and isolate global git config so fallback author is needed
            $git->runGit(['config', '--unset', 'user.name']);
            $git->runGit(['config', '--unset', 'user.email']);

            $shimDir = $git->rootDir . '/bin';
            mkdir($shimDir, 0777, true);
            $logFile = $git->rootDir . '/git-calls.log';
            $realGit = trim((string) shell_exec('command -v git'));
            self::assertNotSame('', $realGit);

            $shimPath = $shimDir . '/git';
            file_put_contents($shimPath, sprintf(<<<'SH'
            #!/bin/sh
            printf '%%s\n' "$*" >> "%s"
            exec "%s" "$@"
            SH, $logFile, $realGit));
            chmod($shimPath, 0755);

            $previousPath = getenv('PATH') ?: '';
            $previousGitConfigGlobal = getenv('GIT_CONFIG_GLOBAL');
            $previousGitConfigNoSystem = getenv('GIT_CONFIG_NOSYSTEM');
            $previousEnvGlobal = $_ENV['GIT_CONFIG_GLOBAL'] ?? null;
            $previousEnvNoSystem = $_ENV['GIT_CONFIG_NOSYSTEM'] ?? null;
            $previousServerGlobal = $_SERVER['GIT_CONFIG_GLOBAL'] ?? null;
            $previousServerNoSystem = $_SERVER['GIT_CONFIG_NOSYSTEM'] ?? null;

            $emptyGlobalConfig = $git->rootDir . '/empty-gitconfig';
            file_put_contents($emptyGlobalConfig, '');

            try {
                putenv('PATH=' . $shimDir . ':' . $previousPath);
                putenv('GIT_CONFIG_GLOBAL=' . $emptyGlobalConfig);
                putenv('GIT_CONFIG_NOSYSTEM=1');
                $_ENV['GIT_CONFIG_GLOBAL'] = $emptyGlobalConfig;
                $_ENV['GIT_CONFIG_NOSYSTEM'] = '1';
                $_SERVER['GIT_CONFIG_GLOBAL'] = $emptyGlobalConfig;
                $_SERVER['GIT_CONFIG_NOSYSTEM'] = '1';

                $runner = new GitProcessRunner($git->repoDir);

                foreach (['Bot 1', 'Bot 2', 'Bot 3'] as $name) {
                    $author = new GitAuthor($name, 'bot@example.com');
                    self::assertSame(['-c', 'user.name=' . $name, '-c', 'user.email=bot@example.com'], $runner->authorArgs($author));
                }
                self::assertSame([], $runner->authorArgs(null));
            } finally {
                putenv('PATH=' . $previousPath);
                if ($previousGitConfigGlobal === false) {
                    putenv('GIT_CONFIG_GLOBAL');
                } else {
                    putenv('GIT_CONFIG_GLOBAL=' . $previousGitConfigGlobal);
                }
                if ($previousGitConfigNoSystem === false) {
                    putenv('GIT_CONFIG_NOSYSTEM');
                } else {
                    putenv('GIT_CONFIG_NOSYSTEM=' . $previousGitConfigNoSystem);
                }
                if ($previousEnvGlobal === null) {
                    unset($_ENV['GIT_CONFIG_GLOBAL']);
                } else {
                    $_ENV['GIT_CONFIG_GLOBAL'] = $previousEnvGlobal;
                }
                if ($previousEnvNoSystem === null) {
                    unset($_ENV['GIT_CONFIG_NOSYSTEM']);
                } else {
                    $_ENV['GIT_CONFIG_NOSYSTEM'] = $previousEnvNoSystem;
                }
                if ($previousServerGlobal === null) {
                    unset($_SERVER['GIT_CONFIG_GLOBAL']);
                } else {
                    $_SERVER['GIT_CONFIG_GLOBAL'] = $previousServerGlobal;
                }
                if ($previousServerNoSystem === null) {
                    unset($_SERVER['GIT_CONFIG_NOSYSTEM']);
                } else {
                    $_SERVER['GIT_CONFIG_NOSYSTEM'] = $previousServerNoSystem;
                }
            }

            $calls = file($logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            self::assertIsArray($calls);
            $configCalls = array_values(array_filter(
                $calls,
                static fn (string $line): bool => str_starts_with($line, 'config --get '),
            ));
            self::assertCount(2, $configCalls);
            self::assertSame(['config --get user.name', 'config --get user.email'], $configCalls);
        } finally {
            $git->cleanup();
        }
    }
}
