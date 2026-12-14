<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Git;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

final readonly class GitWorktreeManager
{
    public function __construct(
        private GitProcessRunner $processRunner,
    ) {
    }

    public function addWorktree(string $worktreePath, string $commitRef): void
    {
        $process = $this->processRunner->run([
            'git',
            'worktree',
            'add',
            '--detach',
            '--end-of-options',
            $worktreePath,
            $commitRef,
        ]);

        if (!$process->isSuccessful()) {
            throw new RuntimeException(sprintf('Failed to create worktree for "%s": %s', $commitRef, $this->processRunner->extractError($process)));
        }
    }

    public function removeWorktree(string $worktreePath): void
    {
        $process = $this->processRunner->run([
            'git',
            'worktree',
            'remove',
            '--force',
            '--end-of-options',
            $worktreePath,
        ]);

        $needsFallback = is_dir($worktreePath) || is_link($worktreePath);
        if ($needsFallback) {
            $this->deleteDirectoryRecursively($worktreePath);
        }

        if ($needsFallback || !$process->isSuccessful()) {
            $this->processRunner->run(['git', 'worktree', 'prune']);
        }
    }

    public function deleteDirectoryRecursively(string $path): void
    {
        // Whitespace-only input is refused, but the path itself is never trimmed:
        // a legitimate directory name may carry leading/trailing whitespace and
        // the filesystem operations below must act on exactly what the caller gave us.
        if (trim($path) === '') {
            return;
        }

        // Refuse any dot segment ("." / "..") instead of trying to normalize it:
        // aliases such as "/tmp/..", "/./" or "link/." would otherwise slip past the
        // lexical root checks below while the filesystem resolves them elsewhere
        // (and "link/." defeats is_link() while still being followed as a directory).
        foreach (preg_split('#[/\\\\]#', $path) ?: [] as $segment) {
            if ($segment === '.' || $segment === '..') {
                return;
            }
        }

        $normalized = str_replace('\\', '/', $path);
        if (strlen($normalized) > 1) {
            $normalized = rtrim($normalized, '/');
        }

        if ($normalized === '' || dirname($normalized) === $normalized || preg_match('#^[A-Za-z]:/?$#', $normalized) === 1) {
            return;
        }

        $target = rtrim($path, '/\\');

        if (is_link($target)) {
            @unlink($target);

            return;
        }

        if (!is_dir($target)) {
            return;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($target, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($iterator as $item) {
            /** @var SplFileInfo $item */
            $pathname = $item->getPathname();
            $parentDir = dirname($pathname);
            if (!is_writable($parentDir)) {
                @chmod($parentDir, 0700);
            }

            if ($item->isLink()) {
                @unlink($pathname);
                continue;
            }

            if ($item->isDir()) {
                @chmod($pathname, 0700);
                @rmdir($pathname);
                continue;
            }

            if (!$item->isWritable()) {
                @chmod($pathname, 0700);
            }
            @unlink($pathname);
        }

        @chmod($target, 0700);
        @rmdir($target);
    }
}
