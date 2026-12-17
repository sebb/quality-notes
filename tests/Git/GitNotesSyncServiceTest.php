<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Git;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Sebb\QualityNotes\Coverage\CoverageSummary;
use Sebb\QualityNotes\Coverage\ItemMetrics;
use Sebb\QualityNotes\Git\BaselineResolutionStrategy;
use Sebb\QualityNotes\Git\GitNotesSyncService;
use Sebb\QualityNotes\Git\GitProcessRunner;
use Sebb\QualityNotes\Git\GitRepository;
use Sebb\QualityNotes\Serializer\QualitySerializer;
use Sebb\QualityNotes\Snapshot\QualitySnapshot;
use Sebb\QualityNotes\Tests\Support\GitRepository as TestGitRepository;

final class GitNotesSyncServiceTest extends TestCase
{
    public function testBuildRemoteTrackingRefNormalizesNotesRefAndSanitizesRemote(): void
    {
        $runner = new GitProcessRunner();
        $service = new GitNotesSyncService($runner, new GitRepository($runner), QualitySerializer::createDefault());

        self::assertSame('refs/notes/remotes/origin/quality', $service->buildRemoteTrackingRef('quality', 'origin'));
        self::assertSame('refs/notes/remotes/origin/quality', $service->buildRemoteTrackingRef('refs/notes/quality', 'origin'));
        self::assertSame('refs/notes/remotes/upstream/quality', $service->buildRemoteTrackingRef('quality', 'upstream'));
        self::assertSame('refs/notes/remotes/my-remote_lock/custom', $service->buildRemoteTrackingRef('/refs/notes/custom/', 'my..remote.lock'));
        self::assertSame('refs/notes/remotes/origin/custom/quality', $service->buildRemoteTrackingRef('refs/custom/quality', 'origin'));
        self::assertSame('refs/notes/remotes/remote/quality', $service->buildRemoteTrackingRef('refs/notes/', '///'));
    }

    public function testHandlesEmptyNoteInvalidNotesRefAndMergeFailure(): void
    {
        $git = TestGitRepository::create('quality-notes-sync-edges', withRemote: true);

        try {
            file_put_contents($git->repoDir . '/app.txt', "v1\n");
            $git->runGit(['add', 'app.txt']);
            $git->runGit(['commit', '-m', 'Initial']);
            $headSha = $git->runGit(['rev-parse', 'HEAD']);
            $git->runGit(['push', '-u', 'origin', 'main']);

            $runner = new GitProcessRunner($git->repoDir);
            $service = new GitNotesSyncService($runner, new GitRepository($runner), QualitySerializer::createDefault());

            // Empty note returns null on readNote()
            $git->runGit(['notes', '--ref=quality', 'add', '-f', '--allow-empty', '-m', '', $headSha]);
            self::assertNull($service->readNote($headSha));

            // listNoteBlobs() returns [] when git notes list fails (e.g. outside a git repository)
            $nonGitRunner = new GitProcessRunner($git->rootDir);
            $nonGitService = new GitNotesSyncService($nonGitRunner, new GitRepository($nonGitRunner), QualitySerializer::createDefault());
            self::assertSame([], $nonGitService->listNoteBlobs('quality'));

            // recordNote() throws RuntimeException when git notes add fails
            try {
                $service->recordNote(
                    new QualitySnapshot(coverage: new CoverageSummary(new ItemMetrics(10, 8))),
                    $headSha,
                    'invalid..ref',
                );
                self::fail('Expected RuntimeException for failed git notes add.');
            } catch (RuntimeException $e) {
                self::assertStringContainsString('Failed to write git note on', $e->getMessage());
            }

            // Push a valid note from a clone so fetchNotes() finds a remote notes ref and executes `git notes merge`
            $cloneDir = $git->createClone('clone-merge-fail', 'Clone', 'clone@example.com');
            $cloneRunner = new GitProcessRunner($cloneDir);
            $cloneService = new GitNotesSyncService($cloneRunner, new GitRepository($cloneRunner), QualitySerializer::createDefault());
            $cloneService->recordNote(
                new QualitySnapshot(coverage: new CoverageSummary(new ItemMetrics(10, 9))),
                $headSha,
            );
            $cloneService->pushNotes();

            $shimDir = $git->rootDir . '/merge-fail-bin';
            mkdir($shimDir, 0777, true);
            $realGit = trim((string) shell_exec('command -v git'));
            self::assertNotSame('', $realGit);

            $shimPath = $shimDir . '/git';
            file_put_contents($shimPath, sprintf(<<<'SH'
            #!/bin/sh
            case " $* " in
                *" notes "*" merge "*)
                    echo "simulated notes merge failure" >&2
                    exit 1
                    ;;
            esac
            exec "%s" "$@"
            SH, $realGit));
            chmod($shimPath, 0755);

            $previousPath = getenv('PATH') ?: '';

            try {
                putenv('PATH=' . $shimDir . ':' . $previousPath);

                $this->expectException(RuntimeException::class);
                $this->expectExceptionMessage('Failed to synchronize quality notes from remote "origin". simulated notes merge failure');
                $service->fetchNotes();
            } finally {
                putenv('PATH=' . $previousPath);
            }
        } finally {
            $git->cleanup();
        }
    }

    public function testResolveBaselineAndGetHistoryPrefilterWithListNoteBlobsToAvoidNPlusOne(): void
    {
        $git = TestGitRepository::create('quality-notes-nplusone');

        try {
            $shas = [];
            for ($i = 1; $i <= 10; ++$i) {
                file_put_contents($git->repoDir . '/app.txt', "v{$i}\n");
                $git->runGit(['add', 'app.txt']);
                $git->runGit(['commit', '-m', "Commit {$i}"]);
                $shas[$i] = $git->runGit(['rev-parse', 'HEAD']);
            }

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

            try {
                putenv('PATH=' . $shimDir . ':' . $previousPath);

                $runner = new GitProcessRunner($git->repoDir);
                $repository = new GitRepository($runner);
                $service = new GitNotesSyncService($runner, $repository, QualitySerializer::createDefault());

                // Phase 1: 0 notes in repo -> 0 `git notes ... show` and 0 `git rev-list` calls
                self::assertNull($service->resolveBaseline('HEAD', BaselineResolutionStrategy::Direct));
                $historyEmpty = $service->getHistory(10, 'HEAD');
                self::assertCount(10, $historyEmpty);

                $callsPhase1 = file($logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
                self::assertIsArray($callsPhase1);
                self::assertSame([], $this->filterCalls($callsPhase1, ' show '));
                self::assertSame([], $this->filterCalls($callsPhase1, 'rev-list'));

                // Phase 2: Add notes on only 2 of the 10 commits (commit 3 and commit 7)
                $service->recordNote(new QualitySnapshot(coverage: new CoverageSummary(new ItemMetrics(100, 70))), $shas[3]);
                $service->recordNote(new QualitySnapshot(coverage: new CoverageSummary(new ItemMetrics(100, 85))), $shas[7]);

                // Clear log file before measuring getHistory and resolveBaseline
                file_put_contents($logFile, '');

                $history = $service->getHistory(10, 'HEAD');
                self::assertCount(10, $history);
                self::assertSame(85.0, $history[3]->snapshot?->coverage?->project->percentage);
                self::assertSame(70.0, $history[7]->snapshot?->coverage?->project->percentage);

                $callsHistory = file($logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
                self::assertIsArray($callsHistory);
                self::assertSame([], $this->filterCalls($callsHistory, ' show '));
                self::assertCount(1, $this->filterCalls($callsHistory, 'cat-file --batch'));

                // Clear log file before measuring resolveBaseline from commit 10 -> hits commit 7
                file_put_contents($logFile, '');

                $baseline = $service->resolveBaseline($shas[10], BaselineResolutionStrategy::Direct);
                self::assertNotNull($baseline);
                self::assertSame($shas[7], $baseline->commitSha);
                self::assertSame(3, $baseline->commitsBehindTarget);

                $callsBaseline = file($logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
                self::assertIsArray($callsBaseline);
                $showCallsBaseline = $this->filterCalls($callsBaseline, ' show ');
                self::assertCount(1, $showCallsBaseline);
                self::assertStringContainsString($shas[7], $showCallsBaseline[0]);
            } finally {
                putenv('PATH=' . $previousPath);
            }
        } finally {
            $git->cleanup();
        }
    }

    /**
     * @param list<string> $calls
     *
     * @return list<string>
     */
    private function filterCalls(array $calls, string $needle): array
    {
        return array_values(array_filter(
            $calls,
            static fn (string $line): bool => str_contains($line, $needle),
        ));
    }
}
