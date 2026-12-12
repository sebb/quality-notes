<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Git;

use SensitiveParameter;
use Symfony\Component\Process\Process;

final class GitProcessRunner
{
    /** @var array<string, bool> */
    private array $gitConfigCache = [];

    public function __construct(
        private readonly ?string $workingDirectory = null,
    ) {
    }

    public function getWorkingDirectory(): ?string
    {
        return $this->workingDirectory;
    }

    /**
     * @param list<string>           $command
     * @param ?array<string, string> $env
     */
    public function run(array $command, #[SensitiveParameter] ?array $env = null, ?string $input = null): Process
    {
        $effectiveEnv = array_merge($env ?? [], ['LC_ALL' => 'C']);
        $process = new Process($command, $this->workingDirectory, $effectiveEnv, $input);
        $process->run();

        return $process;
    }

    /**
     * @return array<string, string>
     */
    public function networkEnv(?GitRemoteAuth $remoteAuth = null): array
    {
        return ['GIT_TERMINAL_PROMPT' => '0'] + ($remoteAuth?->toGitEnv() ?? []);
    }

    public function extractError(Process $process, ?GitRemoteAuth $remoteAuth = null): string
    {
        $rawError = trim($process->getErrorOutput() ?: $process->getOutput());

        return $this->redactSecret($rawError, $remoteAuth);
    }

    public function redactSecret(string $text, ?GitRemoteAuth $remoteAuth): string
    {
        if ($remoteAuth === null || $text === '') {
            return $text;
        }

        $candidates = [];

        if ($remoteAuth->authorizationHeader !== '') {
            $candidates[] = $remoteAuth->authorizationHeader;

            $parts = preg_split('/\s+/', trim($remoteAuth->authorizationHeader), 2);
            if (is_array($parts) && count($parts) === 2 && $parts[1] !== '') {
                $candidates[] = $parts[1];
            }
        }

        if ($remoteAuth->secretToRedact !== '') {
            $candidates[] = $remoteAuth->secretToRedact;
            $candidates[] = rawurlencode($remoteAuth->secretToRedact);
            $candidates[] = urlencode($remoteAuth->secretToRedact);
            $candidates[] = base64_encode($remoteAuth->secretToRedact);
        }

        $candidates = array_values(array_unique($candidates));

        if ($candidates === []) {
            return $text;
        }

        usort($candidates, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        return str_replace($candidates, '***', $text);
    }

    /**
     * @return list<string>
     */
    public function authorArgs(?GitAuthor $fallbackAuthor): array
    {
        if ($fallbackAuthor === null) {
            return [];
        }

        $args = [];

        if (!$this->hasGitConfig('user.name')) {
            $args[] = '-c';
            $args[] = sprintf('user.name=%s', $fallbackAuthor->name);
        }

        if (!$this->hasGitConfig('user.email')) {
            $args[] = '-c';
            $args[] = sprintf('user.email=%s', $fallbackAuthor->email);
        }

        return $args;
    }

    private function hasGitConfig(string $key): bool
    {
        if (array_key_exists($key, $this->gitConfigCache)) {
            return $this->gitConfigCache[$key];
        }

        $process = $this->run(['git', 'config', '--get', $key]);
        $configured = $process->isSuccessful() && trim($process->getOutput()) !== '';
        $this->gitConfigCache[$key] = $configured;

        return $configured;
    }
}
