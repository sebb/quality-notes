<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Command;

use Sebb\QualityNotes\Git\GitAuthor;
use Sebb\QualityNotes\Git\GitNotesStorage;
use Sebb\QualityNotes\Git\GitRemoteAuth;
use Sebb\QualityNotes\Snapshot\QualitySnapshot;
use Symfony\Component\Console\Output\OutputInterface;

final readonly class NoteRecorder
{
    public function record(
        GitNotesStorage $storage,
        QualitySnapshot $snapshot,
        string $commitRef,
        string $notesRef,
        string $remote,
        bool $fetch,
        bool $push,
        OutputInterface $output,
        ?GitAuthor $fallbackAuthor = null,
        ?GitRemoteAuth $remoteAuth = null,
    ): string {
        if ($fetch) {
            $storage->fetchNotes($notesRef, $remote, $fallbackAuthor, $remoteAuth);
        }

        $sha = $storage->recordNote($snapshot, $commitRef, $notesRef, $fallbackAuthor);

        $output->writeln(sprintf(
            '<info>Recorded quality note on commit</info> <comment>%s</comment> <info>(%s).</info>',
            substr($sha, 0, 7),
            $snapshot->formatSummary(),
        ));

        if ($push) {
            $this->push($storage, $notesRef, $remote, $output, $fallbackAuthor, $remoteAuth);
        }

        return $sha;
    }

    public function push(
        GitNotesStorage $storage,
        string $notesRef,
        string $remote,
        OutputInterface $output,
        ?GitAuthor $fallbackAuthor = null,
        ?GitRemoteAuth $remoteAuth = null,
    ): void {
        $storage->pushNotes(
            $notesRef,
            $remote,
            fallbackAuthor: $fallbackAuthor,
            remoteAuth: $remoteAuth,
        );

        $output->writeln(sprintf('<info>Pushed refs/notes/%s to %s.</info>', ltrim($notesRef, '/'), $remote));
    }
}
