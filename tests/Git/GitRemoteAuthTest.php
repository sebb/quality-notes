<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Git;

use PHPUnit\Framework\TestCase;
use Sebb\QualityNotes\Git\GitRemoteAuth;

final class GitRemoteAuthTest extends TestCase
{
    public function testDebugInfoMasksSecretsAndPreservesEmptyStrings(): void
    {
        $auth = new GitRemoteAuth(
            remoteUrl: 'https://gitlab.example.com/group/project.git',
            authorizationHeader: 'Bearer glpat-super-secret-token',
            secretToRedact: 'glpat-super-secret-token',
        );

        $debugInfo = $auth->__debugInfo();
        self::assertSame([
            'remoteUrl' => 'https://gitlab.example.com/group/project.git',
            'authorizationHeader' => '***',
            'secretToRedact' => '***',
        ], $debugInfo);

        $printed = print_r($auth, true);
        self::assertStringNotContainsString('glpat-super-secret-token', $printed);
        self::assertStringNotContainsString('Bearer', $printed);

        $exported = var_export($auth, true);
        self::assertStringContainsString('https://gitlab.example.com/group/project.git', $exported);

        ob_start();
        var_dump($auth);
        $dumped = (string) ob_get_clean();
        self::assertStringNotContainsString('glpat-super-secret-token', $dumped);

        $emptyAuth = new GitRemoteAuth('https://example.com/repo.git', '', '');
        self::assertSame([
            'remoteUrl' => 'https://example.com/repo.git',
            'authorizationHeader' => '',
            'secretToRedact' => '',
        ], $emptyAuth->__debugInfo());
    }

    public function testToGitEnvAppendsToBaseEnvConfigCount(): void
    {
        $auth = new GitRemoteAuth(
            remoteUrl: 'https://gitlab.example.com/group/project.git',
            authorizationHeader: 'Basic dXNlcjpzZWNyZXQ=',
            secretToRedact: 'secret',
        );

        self::assertSame([
            'GIT_CONFIG_COUNT' => '3',
            'GIT_CONFIG_KEY_2' => 'http.https://gitlab.example.com/group/project.git.extraHeader',
            'GIT_CONFIG_VALUE_2' => 'Authorization: Basic dXNlcjpzZWNyZXQ=',
        ], $auth->toGitEnv(['GIT_CONFIG_COUNT' => '2']));

        self::assertSame([
            'GIT_CONFIG_COUNT' => '1',
            'GIT_CONFIG_KEY_0' => 'http.https://gitlab.example.com/group/project.git.extraHeader',
            'GIT_CONFIG_VALUE_0' => 'Authorization: Basic dXNlcjpzZWNyZXQ=',
        ], $auth->toGitEnv([]));

        self::assertSame([
            'GIT_CONFIG_COUNT' => '1',
            'GIT_CONFIG_KEY_0' => 'http.https://gitlab.example.com/group/project.git.extraHeader',
            'GIT_CONFIG_VALUE_0' => 'Authorization: Basic dXNlcjpzZWNyZXQ=',
        ], $auth->toGitEnv(['GIT_CONFIG_COUNT' => 'bad']));
    }

    public function testToGitEnvReadsInheritedProcessEnvironment(): void
    {
        $auth = new GitRemoteAuth(
            remoteUrl: 'https://gitlab.example.com/group/project.git',
            authorizationHeader: 'Bearer tok123',
            secretToRedact: 'tok123',
        );

        $previousEnv = getenv('GIT_CONFIG_COUNT');
        $hadEnvSuperglobal = array_key_exists('GIT_CONFIG_COUNT', $_ENV);
        $previousSuperglobal = $_ENV['GIT_CONFIG_COUNT'] ?? null;

        try {
            putenv('GIT_CONFIG_COUNT=2');
            $_ENV['GIT_CONFIG_COUNT'] = '2';

            self::assertSame([
                'GIT_CONFIG_COUNT' => '3',
                'GIT_CONFIG_KEY_2' => 'http.https://gitlab.example.com/group/project.git.extraHeader',
                'GIT_CONFIG_VALUE_2' => 'Authorization: Bearer tok123',
            ], $auth->toGitEnv());

            putenv('GIT_CONFIG_COUNT=invalid');
            $_ENV['GIT_CONFIG_COUNT'] = 'invalid';

            self::assertSame([
                'GIT_CONFIG_COUNT' => '1',
                'GIT_CONFIG_KEY_0' => 'http.https://gitlab.example.com/group/project.git.extraHeader',
                'GIT_CONFIG_VALUE_0' => 'Authorization: Bearer tok123',
            ], $auth->toGitEnv());

            putenv('GIT_CONFIG_COUNT');
            $_ENV['GIT_CONFIG_COUNT'] = '4';

            self::assertSame([
                'GIT_CONFIG_COUNT' => '5',
                'GIT_CONFIG_KEY_4' => 'http.https://gitlab.example.com/group/project.git.extraHeader',
                'GIT_CONFIG_VALUE_4' => 'Authorization: Bearer tok123',
            ], $auth->toGitEnv());
        } finally {
            if ($previousEnv === false) {
                putenv('GIT_CONFIG_COUNT');
            } else {
                putenv('GIT_CONFIG_COUNT=' . $previousEnv);
            }

            if ($hadEnvSuperglobal) {
                $_ENV['GIT_CONFIG_COUNT'] = $previousSuperglobal;
            } else {
                unset($_ENV['GIT_CONFIG_COUNT']);
            }
        }
    }
}
