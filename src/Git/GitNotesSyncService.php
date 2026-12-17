<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Git;

use InvalidArgumentException;
use JsonException;
use RuntimeException;
use Sebb\QualityNotes\Serializer\QualitySerializer;
use Sebb\QualityNotes\Snapshot\MetricSection;
use Sebb\QualityNotes\Snapshot\QualitySnapshot;
use Symfony\Component\Process\Process;
use Symfony\Component\Serializer\Exception\ExceptionInterface as SerializerExceptionInterface;

final readonly class GitNotesSyncService
{
    public function __construct(
        private GitProcessRunner $processRunner,
        private GitRepository $repository,
        private QualitySerializer $serializer,
    ) {
    }

    public function normalizeNotesRef(string $notesRef): string
    {
        if (str_starts_with($notesRef, 'refs/')) {
            return $notesRef;
        }

        return sprintf('refs/notes/%s', ltrim($notesRef, '/'));
    }

    public function buildRemoteTrackingRef(string $notesRef, string $remote): string
    {
        $shortRef = ltrim($notesRef, '/');
        if (str_starts_with($shortRef, 'refs/notes/')) {
            $shortRef = substr($shortRef, strlen('refs/notes/'));
        } elseif (str_starts_with($shortRef, 'refs/')) {
            $shortRef = substr($shortRef, strlen('refs/'));
        }

        $shortRef = trim($shortRef, '/');
        if ($shortRef === '') {
            $shortRef = 'quality';
        }

        $sanitizedRemote = preg_replace('/[^A-Za-z0-9._-]+/', '-', trim($remote, '/')) ?? '';
        while (str_contains($sanitizedRemote, '..')) {
            $sanitizedRemote = str_replace('..', '-', $sanitizedRemote);
        }
        $sanitizedRemote = trim($sanitizedRemote, '.-');
        if (str_ends_with($sanitizedRemote, '.lock')) {
            $sanitizedRemote = substr($sanitizedRemote, 0, -5) . '_lock';
        }
        if ($sanitizedRemote === '') {
            $sanitizedRemote = 'remote';
        }

        return sprintf('refs/notes/remotes/%s/%s', $sanitizedRemote, $shortRef);
    }

    public function fetchNotes(
        string $notesRef = GitNotesStorage::DEFAULT_NOTES_REF,
        string $remote = 'origin',
        ?GitAuthor $fallbackAuthor = null,
        ?GitRemoteAuth $remoteAuth = null,
    ): void {
        $normalizedRef = $this->normalizeNotesRef($notesRef);
        $remoteTrackingRef = $this->buildRemoteTrackingRef($notesRef, $remote);

        $fetchProcess = $this->processRunner->run([
            'git',
            'fetch',
            '--end-of-options',
            $remoteAuth->remoteUrl ?? $remote,
            sprintf('+%s:%s', $normalizedRef, $remoteTrackingRef),
        ], $this->processRunner->networkEnv($remoteAuth));

        if (!$fetchProcess->isSuccessful()) {
            if (str_contains($fetchProcess->getErrorOutput(), "couldn't find remote ref")) {
                return;
            }

            $this->throwSyncFailure($remote, $fetchProcess, $remoteAuth);
        }

        $this->mergeRemoteNotes($normalizedRef, $remoteTrackingRef, $fallbackAuthor);

        $mergeProcess = $this->processRunner->run([
            'git',
            ...$this->processRunner->authorArgs($fallbackAuthor),
            'notes',
            sprintf('--ref=%s', $normalizedRef),
            'merge',
            '-s',
            'ours',
            '--end-of-options',
            $remoteTrackingRef,
        ]);

        if (!$mergeProcess->isSuccessful()) {
            $this->throwSyncFailure($remote, $mergeProcess, $remoteAuth);
        }
    }

    public function recordNote(
        QualitySnapshot $snapshot,
        string $targetRef = 'HEAD',
        string $notesRef = GitNotesStorage::DEFAULT_NOTES_REF,
        ?GitAuthor $fallbackAuthor = null,
    ): string {
        if ($snapshot->version < 1 || $snapshot->version > QualitySnapshot::CURRENT_VERSION) {
            throw new RuntimeException(sprintf('Cannot record quality note with unsupported schema version %d (supported: 1..%d).', $snapshot->version, QualitySnapshot::CURRENT_VERSION));
        }

        $commitSha = $this->repository->resolveCommitSha($targetRef);

        $snapshotToWrite = $snapshot;
        $existing = $this->readNote($commitSha, $notesRef);
        if ($existing !== null) {
            $snapshotToWrite = $existing->merge($snapshot);
        }

        $this->writeSnapshot($snapshotToWrite, $commitSha, $notesRef, $fallbackAuthor);

        return $commitSha;
    }

    public function pushNotes(
        string $notesRef = GitNotesStorage::DEFAULT_NOTES_REF,
        string $remote = 'origin',
        int $maxAttempts = 3,
        ?GitAuthor $fallbackAuthor = null,
        ?GitRemoteAuth $remoteAuth = null,
    ): void {
        $normalizedRef = $this->normalizeNotesRef($notesRef);
        $attempts = max(1, $maxAttempts);

        for ($attempt = 1; $attempt <= $attempts; ++$attempt) {
            $this->fetchNotes($notesRef, $remote, $fallbackAuthor, $remoteAuth);

            $pushProcess = $this->processRunner->run([
                'git',
                'push',
                '--end-of-options',
                $remoteAuth->remoteUrl ?? $remote,
                $normalizedRef,
            ], $this->processRunner->networkEnv($remoteAuth));

            if ($pushProcess->isSuccessful()) {
                return;
            }

            $errorOutput = $this->processRunner->extractError($pushProcess, $remoteAuth);
            $isConflict = str_contains($errorOutput, 'non-fast-forward')
                || str_contains($errorOutput, 'fetch first');

            if (!$isConflict || $attempt === $attempts) {
                throw new RuntimeException(sprintf('Failed to push git notes ref "%s" to "%s": %s', $normalizedRef, $remote, $errorOutput));
            }

            usleep(100_000 * $attempt);
        }
    }

    public function readNote(string $commitRef, string $notesRef = GitNotesStorage::DEFAULT_NOTES_REF): ?QualitySnapshot
    {
        $normalizedRef = $this->normalizeNotesRef($notesRef);
        $process = $this->processRunner->run([
            'git',
            'notes',
            sprintf('--ref=%s', $normalizedRef),
            'show',
            '--end-of-options',
            $commitRef,
        ]);

        if (!$process->isSuccessful()) {
            return null;
        }

        return $this->tryDeserializeSnapshot($process->getOutput());
    }

    private function tryDeserializeSnapshot(string $raw): ?QualitySnapshot
    {
        $output = trim($raw);
        if ($output === '') {
            return null;
        }

        try {
            $snapshot = $this->serializer->deserializeSnapshot($output);

            return $snapshot->isEmpty() ? null : $snapshot;
        } catch (JsonException|InvalidArgumentException|SerializerExceptionInterface) {
            return null;
        }
    }

    /**
     * @return array<string, string> Map of commit SHA => note blob SHA
     */
    public function listNoteBlobs(string $notesRef): array
    {
        $normalizedRef = $this->normalizeNotesRef($notesRef);
        $process = $this->processRunner->run([
            'git',
            'notes',
            sprintf('--ref=%s', $normalizedRef),
            'list',
        ]);

        if (!$process->isSuccessful()) {
            return [];
        }

        $blobs = [];
        $lines = explode("\n", trim($process->getOutput(), "\r\n"));
        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '') {
                continue;
            }

            $parts = explode(' ', $trimmed, 2);
            if (count($parts) === 2) {
                $blobs[$parts[1]] = $parts[0];
            }
        }

        return $blobs;
    }

    public function resolveBaseline(
        string $baseRef = 'origin/main',
        BaselineResolutionStrategy $strategy = BaselineResolutionStrategy::MergeBase,
        string $notesRef = GitNotesStorage::DEFAULT_NOTES_REF,
        int $maxWalkBack = GitNotesStorage::DEFAULT_MAX_WALK_BACK,
        bool $firstParentOnly = false,
        ?MetricSection $requiredSection = null,
    ): ?ResolvedBaseline {
        $targetCommit = match ($strategy) {
            BaselineResolutionStrategy::MergeBase => $this->repository->resolveMergeBase($baseRef, 'HEAD'),
            BaselineResolutionStrategy::Direct => $this->repository->tryResolveCommitSha($baseRef),
        };

        if ($targetCommit === null) {
            return null;
        }

        $noteBlobs = $this->listNoteBlobs($notesRef);
        if ($noteBlobs === []) {
            return null;
        }

        if (isset($noteBlobs[$targetCommit])) {
            $directNote = $this->readMatchingNote($targetCommit, $notesRef, $requiredSection);
            if ($directNote !== null) {
                return new ResolvedBaseline(
                    commitSha: $targetCommit,
                    snapshot: $directNote,
                    commitsBehindTarget: 0,
                );
            }
        }

        if ($maxWalkBack <= 0) {
            return null;
        }

        $commits = $this->repository->listRevisionWalk($targetCommit, $maxWalkBack + 1, $firstParentOnly);

        foreach ($commits as $index => $sha) {
            if ($index === 0 || !isset($noteBlobs[$sha])) {
                continue;
            }

            $note = $this->readMatchingNote($sha, $notesRef, $requiredSection);
            if ($note !== null) {
                return new ResolvedBaseline(
                    commitSha: $sha,
                    snapshot: $note,
                    commitsBehindTarget: $index,
                );
            }
        }

        return null;
    }

    /**
     * @return list<HistoryEntry>
     */
    public function getHistory(
        ?int $limit = 10,
        string $revisionRange = 'HEAD',
        string $notesRef = GitNotesStorage::DEFAULT_NOTES_REF,
        bool $includeNotes = true,
        bool $firstParentOnly = false,
    ): array {
        $logRows = $this->repository->listLog($revisionRange, $limit, $firstParentOnly);
        if ($logRows === []) {
            return [];
        }

        $noteBlobs = $includeNotes ? $this->listNoteBlobs($notesRef) : [];
        $blobContents = $this->loadNoteBlobsForRows($logRows, $noteBlobs);

        $entries = [];
        foreach ($logRows as $row) {
            $blobSha = $noteBlobs[$row['commitSha']] ?? null;
            $snapshot = ($blobSha !== null && isset($blobContents[$blobSha]))
                ? $this->tryDeserializeSnapshot($blobContents[$blobSha])
                : null;

            $entries[] = new HistoryEntry(
                commitSha: $row['commitSha'],
                shortSha: $row['shortSha'],
                subject: $row['subject'],
                committedAt: $row['committedAt'],
                snapshot: $snapshot,
                firstParentSha: $row['firstParentSha'],
            );
        }

        return $entries;
    }

    /**
     * @param list<array{commitSha: string, shortSha: string, committedAt: string, firstParentSha: ?string, subject: string}> $logRows
     * @param array<string, string>                                                                                           $noteBlobs
     *
     * @return array<string, string>
     */
    private function loadNoteBlobsForRows(array $logRows, array $noteBlobs): array
    {
        if ($noteBlobs === []) {
            return [];
        }

        $neededBlobs = [];
        foreach ($logRows as $row) {
            if (isset($noteBlobs[$row['commitSha']])) {
                $neededBlobs[] = $noteBlobs[$row['commitSha']];
            }
        }

        return $this->repository->readBlobsBatch($neededBlobs);
    }

    private function mergeRemoteNotes(string $notesRef, string $remoteTrackingRef, ?GitAuthor $fallbackAuthor = null): void
    {
        $localBlobs = $this->listNoteBlobs($notesRef);
        $remoteBlobs = $this->listNoteBlobs($remoteTrackingRef);

        foreach ($remoteBlobs as $commitSha => $remoteBlobSha) {
            if (!isset($localBlobs[$commitSha]) || $localBlobs[$commitSha] === $remoteBlobSha) {
                continue;
            }

            $remoteSnapshot = $this->readNote($commitSha, $remoteTrackingRef);
            $localSnapshot = $this->readNote($commitSha, $notesRef);

            if ($remoteSnapshot !== null && $localSnapshot !== null) {
                if ($remoteSnapshot->version <= QualitySnapshot::CURRENT_VERSION && $localSnapshot->version <= QualitySnapshot::CURRENT_VERSION) {
                    $this->writeSnapshot($remoteSnapshot->merge($localSnapshot), $commitSha, $notesRef, $fallbackAuthor);
                } elseif ($remoteSnapshot->version > QualitySnapshot::CURRENT_VERSION && $localSnapshot->version <= QualitySnapshot::CURRENT_VERSION) {
                    $this->writeSnapshot($remoteSnapshot, $commitSha, $notesRef, $fallbackAuthor);
                }
            } elseif ($remoteSnapshot !== null) {
                $this->writeSnapshot($remoteSnapshot, $commitSha, $notesRef, $fallbackAuthor);
            }
        }
    }

    private function throwSyncFailure(string $remote, Process $process, ?GitRemoteAuth $remoteAuth = null): never
    {
        $errorOutput = $this->processRunner->extractError($process, $remoteAuth);
        $suffix = $errorOutput !== '' ? ' ' . $errorOutput : '';

        throw new RuntimeException(sprintf('Failed to synchronize quality notes from remote "%s".%s', $remote, $suffix));
    }

    private function writeSnapshot(
        QualitySnapshot $snapshot,
        string $commitSha,
        string $notesRef,
        ?GitAuthor $fallbackAuthor = null,
    ): void {
        $normalizedRef = $this->normalizeNotesRef($notesRef);
        $process = $this->processRunner->run([
            'git',
            ...$this->processRunner->authorArgs($fallbackAuthor),
            'notes',
            sprintf('--ref=%s', $normalizedRef),
            'add',
            '-f',
            '-F',
            '-',
            '--end-of-options',
            $commitSha,
        ], input: $this->serializer->serializeSnapshot($snapshot));

        if (!$process->isSuccessful()) {
            throw new RuntimeException(sprintf('Failed to write git note on "%s": %s', $commitSha, $this->processRunner->extractError($process)));
        }
    }

    private function readMatchingNote(string $commitSha, string $notesRef, ?MetricSection $requiredSection): ?QualitySnapshot
    {
        $note = $this->readNote($commitSha, $notesRef);
        if ($note === null) {
            return null;
        }

        if ($requiredSection !== null && !$note->hasSection($requiredSection)) {
            return null;
        }

        return $note;
    }
}
