<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Git;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Sebb\QualityNotes\Git\GitProcessRunner;
use Sebb\QualityNotes\Git\GitRepository;
use Sebb\QualityNotes\Tests\Support\GitRepository as TestGitRepository;

final class GitRepositoryTest extends TestCase
{
    public function testResolveMergeBaseFallsBackForOrphanBranchesAndRevisionWalkHandlesBounds(): void
    {
        $git = TestGitRepository::create('quality-notes-repo');

        try {
            file_put_contents($git->repoDir . '/app.txt', "main\n");
            $git->runGit(['add', 'app.txt']);
            $git->runGit(['commit', '-m', 'Main commit']);
            $mainSha = $git->runGit(['rev-parse', 'HEAD']);

            $git->runGit(['checkout', '--orphan', 'orphan-branch']);
            file_put_contents($git->repoDir . '/orphan.txt', "orphan\n");
            $git->runGit(['add', 'orphan.txt']);
            $git->runGit(['commit', '-m', 'Orphan commit']);
            $orphanSha = $git->runGit(['rev-parse', 'HEAD']);

            $repository = new GitRepository(new GitProcessRunner($git->repoDir));

            // No common ancestor -> merge-base fails -> falls back to tryResolveCommitSha($baseRef)
            self::assertSame($mainSha, $repository->resolveMergeBase($mainSha, $orphanSha));
            self::assertNull($repository->resolveMergeBase('nonexistent-ref', $orphanSha));

            // listRevisionWalk bounds and failure handling
            self::assertSame([], $repository->listRevisionWalk($orphanSha, 0));
            self::assertSame([], $repository->listRevisionWalk($orphanSha, -2));
            self::assertSame([], $repository->listRevisionWalk('nonexistent-ref', 5));
        } finally {
            $git->cleanup();
        }
    }

    public function testListLogSkipsMalformedOutputLines(): void
    {
        $git = TestGitRepository::create('quality-notes-repo-log');

        try {
            $shimDir = $git->rootDir . '/bin';
            mkdir($shimDir, 0777, true);
            $realGit = trim((string) shell_exec('command -v git'));
            self::assertNotSame('', $realGit);

            $shimPath = $shimDir . '/git';
            file_put_contents($shimPath, sprintf(<<<'SH'
            #!/bin/sh
            if [ "$1" = "log" ]; then
                printf 'malformed-line\twithout-five-columns\n'
                printf 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa\taaaaaaa\t2026-01-01\t\tValid subject\n'
                exit 0
            fi
            exec "%s" "$@"
            SH, $realGit));
            chmod($shimPath, 0755);

            $previousPath = getenv('PATH') ?: '';

            try {
                putenv('PATH=' . $shimDir . ':' . $previousPath);

                $repository = new GitRepository(new GitProcessRunner($git->repoDir));
                $rows = $repository->listLog('HEAD', 5);

                self::assertCount(1, $rows);
                self::assertSame('aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', $rows[0]['commitSha']);
                self::assertSame('Valid subject', $rows[0]['subject']);
                self::assertNull($rows[0]['firstParentSha']);
            } finally {
                putenv('PATH=' . $previousPath);
            }
        } finally {
            $git->cleanup();
        }
    }

    public function testReadBlobsBatchHandlesEmptyMissingAndFailure(): void
    {
        $git = TestGitRepository::create('quality-notes-repo-batch');

        try {
            $sha = $git->commitFile('hello.txt', "hello\n", 'Add hello');
            $blobSha = $git->runGit(['rev-parse', $sha . ':hello.txt']);

            $repository = new GitRepository(new GitProcessRunner($git->repoDir));
            self::assertSame([], $repository->readBlobsBatch([]));

            $blobs = $repository->readBlobsBatch([$sha, '0000000000000000000000000000000000000000', $blobSha, $blobSha]);
            self::assertSame([$blobSha => "hello\n"], $blobs);

            $nonRepo = new GitRepository(new GitProcessRunner(sys_get_temp_dir()));
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Failed to read git blobs in batch:');
            $nonRepo->readBlobsBatch([$blobSha]);
        } finally {
            $git->cleanup();
        }
    }

    public function testGetCurrentBranchNameReturnsBranchOrNullOnDetachedHead(): void
    {
        $git = TestGitRepository::create('quality-notes-repo-branch');

        try {
            $sha = $git->commitFile('hello.txt', "hello\n", 'Add hello');
            $repository = new GitRepository(new GitProcessRunner($git->repoDir));

            self::assertSame('main', $repository->getCurrentBranchName());

            $git->runGit(['checkout', '--detach', $sha]);
            self::assertNull($repository->getCurrentBranchName());
        } finally {
            $git->cleanup();
        }
    }
}
