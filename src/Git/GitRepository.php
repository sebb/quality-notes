<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Git;

use RuntimeException;

final readonly class GitRepository
{
    public function __construct(
        private GitProcessRunner $processRunner,
    ) {
    }

    public function getRepositoryRoot(): string
    {
        $process = $this->processRunner->run(['git', 'rev-parse', '--show-toplevel']);

        if ($process->isSuccessful()) {
            return trim($process->getOutput());
        }

        return $this->processRunner->getWorkingDirectory() ?? (getcwd() ?: '.');
    }

    public function getRemoteUrl(string $remote = 'origin'): ?string
    {
        $process = $this->processRunner->run(['git', 'remote', 'get-url', '--end-of-options', $remote]);

        if (!$process->isSuccessful()) {
            return null;
        }

        $url = trim($process->getOutput());

        return $url !== '' ? $url : null;
    }

    public function fetchBranchRef(
        string $branch,
        string $remote = 'origin',
        ?GitRemoteAuth $remoteAuth = null,
    ): void {
        $normalizedBranch = ltrim($branch, '/');
        if (str_starts_with($normalizedBranch, 'refs/heads/')) {
            $normalizedBranch = substr($normalizedBranch, strlen('refs/heads/'));
        }

        $fetchProcess = $this->processRunner->run([
            'git',
            'fetch',
            '--end-of-options',
            $remoteAuth->remoteUrl ?? $remote,
            sprintf('+refs/heads/%s:refs/remotes/%s/%s', $normalizedBranch, $remote, $normalizedBranch),
        ], $this->processRunner->networkEnv($remoteAuth));

        if (!$fetchProcess->isSuccessful()) {
            $errorOutput = $this->processRunner->extractError($fetchProcess, $remoteAuth);
            $suffix = $errorOutput !== '' ? ': ' . $errorOutput : '';

            throw new RuntimeException(sprintf('Failed to fetch base branch "%s" from remote "%s"%s', $normalizedBranch, $remote, $suffix));
        }
    }

    public function resolveCommitSha(string $ref): string
    {
        $sha = $this->tryResolveCommitSha($ref);
        if ($sha === null) {
            throw new RuntimeException(sprintf('Could not resolve Git reference "%s".', $ref));
        }

        return $sha;
    }

    public function tryResolveCommitSha(string $ref): ?string
    {
        $process = $this->processRunner->run([
            'git',
            'rev-parse',
            '--verify',
            '--end-of-options',
            sprintf('%s^{commit}', $ref),
        ]);

        if (!$process->isSuccessful()) {
            return null;
        }

        $sha = trim($process->getOutput());

        return $sha !== '' ? $sha : null;
    }

    public function getCurrentBranchName(): ?string
    {
        $process = $this->processRunner->run(['git', 'symbolic-ref', '--short', '-q', 'HEAD']);

        if (!$process->isSuccessful()) {
            return null;
        }

        $branch = trim($process->getOutput());

        return $branch !== '' ? $branch : null;
    }

    public function resolveMergeBase(string $baseRef, string $headRef): ?string
    {
        $process = $this->processRunner->run([
            'git',
            'merge-base',
            '--end-of-options',
            $baseRef,
            $headRef,
        ]);

        if (!$process->isSuccessful()) {
            return $this->tryResolveCommitSha($baseRef);
        }

        $sha = trim($process->getOutput());

        return $sha !== '' ? $sha : null;
    }

    /**
     * @return list<string>
     */
    public function listRevisionWalk(string $targetCommit, int $maxCount, bool $firstParentOnly = false): array
    {
        if ($maxCount <= 0) {
            return [];
        }

        $command = ['git', 'rev-list'];

        if ($firstParentOnly) {
            $command[] = '--first-parent';
        }

        $command[] = '-n';
        $command[] = (string) $maxCount;
        $command[] = '--end-of-options';
        $command[] = $targetCommit;
        $command[] = '--';

        $process = $this->processRunner->run($command);

        if (!$process->isSuccessful()) {
            return [];
        }

        return array_values(array_filter(
            array_map('trim', explode("\n", $process->getOutput())),
            static fn (string $line): bool => $line !== '',
        ));
    }

    /**
     * @return list<array{commitSha: string, shortSha: string, committedAt: string, firstParentSha: ?string, subject: string}>
     */
    public function listLog(string $revisionRange, ?int $limit, bool $firstParentOnly = false): array
    {
        $command = [
            'git',
            'log',
            '--format=%H%x09%h%x09%cs%x09%P%x09%s',
        ];

        if ($firstParentOnly) {
            $command[] = '--first-parent';
        }

        if ($limit !== null) {
            $command[] = '-n';
            $command[] = (string) max(1, $limit);
        }

        $command[] = '--end-of-options';
        $command[] = $revisionRange;
        $command[] = '--';

        $process = $this->processRunner->run($command);

        if (!$process->isSuccessful()) {
            throw new RuntimeException(sprintf('Failed to read git log for "%s": %s', $revisionRange, $this->processRunner->extractError($process)));
        }

        $lines = array_filter(
            explode("\n", trim($process->getOutput(), "\r\n")),
            static fn (string $line): bool => $line !== '',
        );

        $rows = [];
        foreach ($lines as $line) {
            $parts = explode("\t", $line, 5);
            if (count($parts) < 5) {
                continue;
            }

            [$fullSha, $shortSha, $date, $parents, $subject] = $parts;
            $firstParentSha = $parents !== '' ? explode(' ', $parents, 2)[0] : null;
            $rows[] = [
                'commitSha' => $fullSha,
                'shortSha' => $shortSha,
                'committedAt' => $date,
                'firstParentSha' => $firstParentSha,
                'subject' => $subject,
            ];
        }

        return $rows;
    }

    /**
     * @param list<string> $blobShas
     *
     * @return array<string, string>
     */
    public function readBlobsBatch(array $blobShas): array
    {
        $uniqueShas = array_values(array_unique($blobShas));
        if ($uniqueShas === []) {
            return [];
        }

        $process = $this->processRunner->run(
            ['git', 'cat-file', '--batch'],
            input: implode("\n", $uniqueShas) . "\n",
        );

        if (!$process->isSuccessful()) {
            throw new RuntimeException(sprintf('Failed to read git blobs in batch: %s', $this->processRunner->extractError($process)));
        }

        return $this->parseCatFileBatchOutput($process->getOutput());
    }

    /**
     * @return array<string, string>
     */
    private function parseCatFileBatchOutput(string $raw): array
    {
        $blobs = [];
        $offset = 0;
        $length = strlen($raw);

        while ($offset < $length && ($newlinePos = strpos($raw, "\n", $offset)) !== false) {
            $header = substr($raw, $offset, $newlinePos - $offset);
            $offset = $newlinePos + 1;
            $parts = explode(' ', $header);
            if (count($parts) !== 3 || preg_match('/^\d+$/', $parts[2]) !== 1) {
                continue;
            }

            $size = (int) $parts[2];
            if ($parts[1] === 'blob' && $offset + $size <= $length) {
                $blobs[$parts[0]] = substr($raw, $offset, $size);
            }
            $offset += $size + 1;
        }

        return $blobs;
    }

    public function readFileAtCommit(string $commitSha, string $relativePath): ?string
    {
        $normalizedPath = ltrim(str_replace('\\', '/', $relativePath), '/');
        if ($normalizedPath === '') {
            return null;
        }

        $process = $this->processRunner->run([
            'git',
            'show',
            '--end-of-options',
            sprintf('%s:%s', $commitSha, $normalizedPath),
        ]);

        if (!$process->isSuccessful()) {
            return null;
        }

        return $process->getOutput();
    }
}
