<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Command;

use PHPUnit\Framework\TestCase;
use Sebb\QualityNotes\Command\NoteRecorder;
use Sebb\QualityNotes\Coverage\CoverageSummary;
use Sebb\QualityNotes\Coverage\ItemMetrics;
use Sebb\QualityNotes\Snapshot\QualitySnapshot;
use Sebb\QualityNotes\Tests\Support\GitRepository;
use Sebb\QualityNotes\Tests\Support\TestContainerFactory;
use Symfony\Component\Console\Output\BufferedOutput;

final class NoteRecorderTest extends TestCase
{
    private GitRepository $git;

    protected function setUp(): void
    {
        $this->git = GitRepository::create('quality-notes-recorder', withRemote: true);
    }

    protected function tearDown(): void
    {
        $this->git->cleanup();
    }

    public function testRecordWithoutFetchOrPushWritesNoteAndFormattedSummary(): void
    {
        $commitSha = $this->git->commitFile('a.txt', "a\n", 'Initial commit');
        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        $recorder = new NoteRecorder();
        $output = new BufferedOutput();

        $snapshot = new QualitySnapshot(coverage: new CoverageSummary(new ItemMetrics(20, 15)));
        $recordedSha = $recorder->record(
            $storage,
            $snapshot,
            'HEAD',
            'quality',
            'origin',
            fetch: false,
            push: false,
            output: $output,
        );

        self::assertSame($commitSha, $recordedSha);
        $text = $output->fetch();
        self::assertStringContainsString('Recorded quality note on commit ' . substr($commitSha, 0, 7), $text);
        self::assertStringContainsString('coverage 75.00% (15/20 statements)', $text);
        self::assertStringNotContainsString('Pushed refs/notes/', $text);
        self::assertSame(75.0, $storage->readNote($commitSha)?->coverage?->project->percentage);
    }

    public function testRecordWithFetchAndPushSynchronizesWithRemoteAndNormalizesLeadingSlash(): void
    {
        $commit1Sha = $this->git->commitFile('a.txt', "a\n", 'Commit 1');
        $this->git->runGit(['push', '-u', 'origin', 'main']);

        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        $storage->recordNote(new QualitySnapshot(coverage: new CoverageSummary(new ItemMetrics(10, 5))), $commit1Sha, 'custom-ref');
        $storage->pushNotes('custom-ref', 'origin');

        // Delete local notes ref so fetch=true must retrieve commit1's note before recording commit2
        $this->git->runGit(['update-ref', '-d', 'refs/notes/custom-ref']);
        $commit2Sha = $this->git->commitFile('b.txt', "b\n", 'Commit 2');
        $this->git->runGit(['push', 'origin', 'main']);

        $recorder = new NoteRecorder();
        $output = new BufferedOutput();
        $recorder->record(
            $storage,
            new QualitySnapshot(coverage: new CoverageSummary(new ItemMetrics(10, 9))),
            'HEAD',
            'custom-ref',
            'origin',
            fetch: true,
            push: true,
            output: $output,
        );

        $text = $output->fetch();
        self::assertStringContainsString('Recorded quality note on commit ' . substr($commit2Sha, 0, 7), $text);
        self::assertStringContainsString('Pushed refs/notes/custom-ref to origin.', $text);
        self::assertSame(50.0, $storage->readNote($commit1Sha, 'custom-ref')?->coverage?->project->percentage);
        self::assertSame(90.0, $storage->readNote($commit2Sha, 'custom-ref')?->coverage?->project->percentage);
    }
}
