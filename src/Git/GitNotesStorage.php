<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Git;

use Sebb\QualityNotes\Serializer\QualitySerializer;
use Sebb\QualityNotes\Snapshot\MetricSection;
use Sebb\QualityNotes\Snapshot\QualitySnapshot;

final readonly class GitNotesStorage
{
    public const string DEFAULT_NOTES_REF = 'quality';
    public const int DEFAULT_MAX_WALK_BACK = 50;

    private GitRepository $repository;
    private GitWorktreeManager $worktreeManager;
    private GitNotesSyncService $syncService;

    public function __construct(
        QualitySerializer $serializer,
        ?string $workingDirectory = null,
        ?GitProcessRunner $processRunner = null,
        ?GitRepository $repository = null,
        ?GitWorktreeManager $worktreeManager = null,
        ?GitNotesSyncService $syncService = null,
    ) {
        $runner = $processRunner ?? new GitProcessRunner($workingDirectory);
        $this->repository = $repository ?? new GitRepository($runner);
        $this->worktreeManager = $worktreeManager ?? new GitWorktreeManager($runner);
        $this->syncService = $syncService ?? new GitNotesSyncService($runner, $this->repository, $serializer);
    }

    public function fetchNotes(
        string $notesRef = self::DEFAULT_NOTES_REF,
        string $remote = 'origin',
        ?GitAuthor $fallbackAuthor = null,
        ?GitRemoteAuth $remoteAuth = null,
    ): void {
        $this->syncService->fetchNotes($notesRef, $remote, $fallbackAuthor, $remoteAuth);
    }

    public function getRemoteUrl(string $remote = 'origin'): ?string
    {
        return $this->repository->getRemoteUrl($remote);
    }

    public function fetchBranchRef(
        string $branch,
        string $remote = 'origin',
        ?GitRemoteAuth $remoteAuth = null,
    ): void {
        $this->repository->fetchBranchRef($branch, $remote, $remoteAuth);
    }

    public function recordNote(
        QualitySnapshot $snapshot,
        string $targetRef = 'HEAD',
        string $notesRef = self::DEFAULT_NOTES_REF,
        ?GitAuthor $fallbackAuthor = null,
    ): string {
        return $this->syncService->recordNote($snapshot, $targetRef, $notesRef, $fallbackAuthor);
    }

    public function pushNotes(
        string $notesRef = self::DEFAULT_NOTES_REF,
        string $remote = 'origin',
        int $maxAttempts = 3,
        ?GitAuthor $fallbackAuthor = null,
        ?GitRemoteAuth $remoteAuth = null,
    ): void {
        $this->syncService->pushNotes($notesRef, $remote, $maxAttempts, $fallbackAuthor, $remoteAuth);
    }

    public function readNote(string $commitRef, string $notesRef = self::DEFAULT_NOTES_REF): ?QualitySnapshot
    {
        return $this->syncService->readNote($commitRef, $notesRef);
    }

    public function resolveBaseline(
        string $baseRef = 'origin/main',
        BaselineResolutionStrategy $strategy = BaselineResolutionStrategy::MergeBase,
        string $notesRef = self::DEFAULT_NOTES_REF,
        int $maxWalkBack = self::DEFAULT_MAX_WALK_BACK,
        bool $firstParentOnly = false,
        ?MetricSection $requiredSection = null,
    ): ?ResolvedBaseline {
        return $this->syncService->resolveBaseline(
            $baseRef,
            $strategy,
            $notesRef,
            $maxWalkBack,
            $firstParentOnly,
            $requiredSection,
        );
    }

    /**
     * @return list<HistoryEntry>
     */
    public function getHistory(
        ?int $limit = 10,
        string $revisionRange = 'HEAD',
        string $notesRef = self::DEFAULT_NOTES_REF,
        bool $includeNotes = true,
        bool $firstParentOnly = false,
    ): array {
        return $this->syncService->getHistory($limit, $revisionRange, $notesRef, $includeNotes, $firstParentOnly);
    }

    public function getRepositoryRoot(): string
    {
        return $this->repository->getRepositoryRoot();
    }

    public function getCurrentBranchName(): ?string
    {
        return $this->repository->getCurrentBranchName();
    }

    public function addWorktree(string $worktreePath, string $commitRef): void
    {
        $this->worktreeManager->addWorktree($worktreePath, $commitRef);
    }

    public function removeWorktree(string $worktreePath): void
    {
        $this->worktreeManager->removeWorktree($worktreePath);
    }

    public function resolveCommitSha(string $ref): string
    {
        return $this->repository->resolveCommitSha($ref);
    }

    public function readFileAtCommit(string $commitSha, string $relativePath): ?string
    {
        return $this->repository->readFileAtCommit($commitSha, $relativePath);
    }
}
