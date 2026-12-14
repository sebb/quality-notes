<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Git;

use PHPUnit\Framework\TestCase;
use Sebb\QualityNotes\Git\GitProcessRunner;
use Sebb\QualityNotes\Git\GitWorktreeManager;
use Sebb\QualityNotes\Tests\Support\GitRepository;

final class GitWorktreeManagerTest extends TestCase
{
    public function testRemoveWorktreeFallbackDeletesReadOnlyNestedFilesWithoutFollowingSymlinksAndPrunes(): void
    {
        $git = GitRepository::create('quality-notes-worktree');

        try {
            file_put_contents($git->repoDir . '/app.txt', "init\n");
            $git->runGit(['add', 'app.txt']);
            $git->runGit(['commit', '-m', 'Initial commit']);
            $headSha = $git->runGit(['rev-parse', 'HEAD']);

            $manager = new GitWorktreeManager(new GitProcessRunner($git->repoDir));

            // 1. Registered worktree with dirty/read-only files + symlink to external sentinel directory
            $worktreePath = $git->rootDir . '/wt-fallback';
            $manager->addWorktree($worktreePath, $headSha);
            self::assertDirectoryExists($worktreePath);

            $externalTargetDir = $git->rootDir . '/external-sentinel-dir';
            mkdir($externalTargetDir, 0777, true);
            $sentinelFile = $externalTargetDir . '/keep.txt';
            file_put_contents($sentinelFile, 'do-not-delete');

            $externalTargetFile = $git->rootDir . '/external-sentinel-file.txt';
            file_put_contents($externalTargetFile, 'also-keep');

            $nestedReadOnlyDir = $worktreePath . '/nested/readonly';
            mkdir($nestedReadOnlyDir, 0777, true);
            $readOnlyFile = $nestedReadOnlyDir . '/locked.txt';
            file_put_contents($readOnlyFile, 'locked-content');
            chmod($readOnlyFile, 0444);
            chmod($nestedReadOnlyDir, 0555);

            symlink($externalTargetDir, $worktreePath . '/symlink-dir');
            symlink($externalTargetFile, $worktreePath . '/symlink-file');

            // Make git worktree metadata broken so `git worktree remove --force` fails and fallback runs,
            // and verify pure-PHP fallback removes the directory without touching symlink targets.
            $git->runGit(['worktree', 'lock', $worktreePath]);
            $manager->removeWorktree($worktreePath);

            self::assertDirectoryDoesNotExist($worktreePath);
            self::assertFileExists($sentinelFile);
            self::assertSame('do-not-delete', file_get_contents($sentinelFile));
            self::assertFileExists($externalTargetFile);
            self::assertSame('also-keep', file_get_contents($externalTargetFile));

            // 2. Unregistered leftover directory with read-only content
            $leftoverDir = $git->rootDir . '/leftover';
            mkdir($leftoverDir . '/sub', 0777, true);
            file_put_contents($leftoverDir . '/sub/file.txt', 'data');
            chmod($leftoverDir . '/sub/file.txt', 0444);
            $manager->removeWorktree($leftoverDir);
            self::assertDirectoryDoesNotExist($leftoverDir);

            // 3. Verify git worktree prune cleaned up stale worktree metadata when directory was deleted manually
            $staleWorktree = $git->rootDir . '/wt-stale';
            $manager->addWorktree($staleWorktree, $headSha);
            $manager->deleteDirectoryRecursively($staleWorktree);
            self::assertDirectoryDoesNotExist($staleWorktree);
            $manager->removeWorktree($staleWorktree);

            $worktreeList = $git->runGit(['worktree', 'list', '--porcelain']);
            self::assertStringNotContainsString('wt-stale', $worktreeList);
        } finally {
            // Ensure permissions are restored if test failed mid-way so cleanup() can remove temp dir
            $roDir = $git->rootDir . '/wt-fallback/nested/readonly';
            if (is_dir($roDir)) {
                @chmod($roDir, 0755);
            }
            $git->cleanup();
        }
    }

    public function testDeleteDirectoryRecursivelyRefusesEmptyAndRootPathsCleanly(): void
    {
        $manager = new GitWorktreeManager(new GitProcessRunner());

        $manager->deleteDirectoryRecursively('');
        $manager->deleteDirectoryRecursively('   ');
        $manager->deleteDirectoryRecursively('/');
        $manager->deleteDirectoryRecursively('///');
        $manager->deleteDirectoryRecursively('C:\\');

        $manager->removeWorktree('');
        $manager->removeWorktree('/');

        self::assertDirectoryExists('/');
    }

    public function testDeleteDirectoryRecursivelyRefusesDotSegmentAliasesAndSymlinkDotTraversal(): void
    {
        $tempRoot = sys_get_temp_dir() . '/quality-notes-wt-dots-' . bin2hex(random_bytes(4));
        mkdir($tempRoot . '/sub', 0777, true);
        file_put_contents($tempRoot . '/sub/inner.txt', 'inner');
        file_put_contents($tempRoot . '/top.txt', 'top');

        $targetDir = $tempRoot . '/target-dir';
        mkdir($targetDir, 0777, true);
        file_put_contents($targetDir . '/keep.txt', 'keep');
        symlink($targetDir, $tempRoot . '/link');

        $manager = new GitWorktreeManager(new GitProcessRunner());

        try {
            // "<root>/sub/.." resolves to <root>: must be refused, not walked.
            $manager->deleteDirectoryRecursively($tempRoot . '/sub/..');
            $manager->deleteDirectoryRecursively($tempRoot . '/sub/../');
            $manager->deleteDirectoryRecursively($tempRoot . '/./');
            $manager->deleteDirectoryRecursively($tempRoot . '/sub\\..');
            // "link/." defeats is_link() but would still be followed as a directory.
            $manager->deleteDirectoryRecursively($tempRoot . '/link/.');
            $manager->deleteDirectoryRecursively('/tmp/..');
            $manager->deleteDirectoryRecursively('/./');

            self::assertFileExists($tempRoot . '/sub/inner.txt');
            self::assertFileExists($tempRoot . '/top.txt');
            self::assertFileExists($targetDir . '/keep.txt');
            self::assertTrue(is_link($tempRoot . '/link'));
            self::assertDirectoryExists('/tmp');
        } finally {
            $manager->deleteDirectoryRecursively($tempRoot);
        }

        self::assertDirectoryDoesNotExist($tempRoot);
    }

    public function testDeleteDirectoryRecursivelyDoesNotTrimWhitespaceBearingPaths(): void
    {
        $tempRoot = sys_get_temp_dir() . '/quality-notes-wt-ws-' . bin2hex(random_bytes(4));
        $plainDir = $tempRoot . '/ws';
        $paddedDir = $tempRoot . '/ws ';
        mkdir($plainDir, 0777, true);
        mkdir($paddedDir, 0777, true);
        file_put_contents($plainDir . '/plain.txt', 'plain');
        file_put_contents($paddedDir . '/padded.txt', 'padded');

        $manager = new GitWorktreeManager(new GitProcessRunner());

        try {
            $manager->deleteDirectoryRecursively($paddedDir);

            self::assertDirectoryDoesNotExist($paddedDir);
            self::assertFileExists($plainDir . '/plain.txt');
        } finally {
            $manager->deleteDirectoryRecursively($tempRoot);
        }
    }

    public function testDeleteDirectoryRecursivelyHandlesSymlinksAndNonDirectoryPaths(): void
    {
        $tempRoot = sys_get_temp_dir() . '/quality-notes-wt-edge-' . bin2hex(random_bytes(4));
        mkdir($tempRoot, 0777, true);
        $manager = new GitWorktreeManager(new GitProcessRunner());

        try {
            $targetDir = $tempRoot . '/target-dir';
            mkdir($targetDir, 0777, true);
            file_put_contents($targetDir . '/keep.txt', 'keep');

            $symlinkPath = $tempRoot . '/dir-link';
            symlink($targetDir, $symlinkPath);
            self::assertDirectoryExists($symlinkPath);

            $manager->deleteDirectoryRecursively($symlinkPath);
            self::assertFalse(is_link($symlinkPath));
            self::assertFileDoesNotExist($symlinkPath);
            self::assertDirectoryExists($targetDir);
            self::assertFileExists($targetDir . '/keep.txt');

            $regularFile = $tempRoot . '/regular.txt';
            file_put_contents($regularFile, 'hello');
            $manager->deleteDirectoryRecursively($regularFile);
            self::assertFileExists($regularFile);

            $manager->deleteDirectoryRecursively($tempRoot . '/missing-path');
            self::assertDirectoryDoesNotExist($tempRoot . '/missing-path');
        } finally {
            $manager->deleteDirectoryRecursively($tempRoot);
        }
    }
}
