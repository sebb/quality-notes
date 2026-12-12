<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Command;

use Sebb\QualityNotes\Command\Input\BaselineInput;
use Sebb\QualityNotes\Command\Input\GitNotesInput;
use Sebb\QualityNotes\Command\Input\MetricSourceInput;
use Sebb\QualityNotes\Serializer\QualitySerializer;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\MapInput;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'record',
    description: 'Collect code quality metrics and record a compact summary in Git notes.',
)]
final readonly class RecordCommand
{
    public function __construct(
        private ConsoleIo $io,
        private CommandRuntimeFactory $runtimeFactory,
        private NoteRecorder $noteRecorder,
        private QualitySerializer $serializer,
    ) {
    }

    public function __invoke(
        OutputInterface $output,
        #[MapInput]
        MetricSourceInput $sources,
        #[MapInput]
        BaselineInput $baselines,
        #[MapInput]
        GitNotesInput $gitNotes,
        #[Option(description: 'Target commit reference to attach the quality note to', shortcut: 'c')]
        string $commit = 'HEAD',
        #[Option(description: 'Push the updated quality notes ref to the remote repository', shortcut: 'p')]
        bool $push = false,
        #[Option(description: 'Print the generated JSON quality note to stdout without writing to Git')]
        bool $dryRun = false,
    ): int {
        return $this->io->run($output, function () use ($output, $sources, $baselines, $gitNotes, $commit, $push, $dryRun): int {
            $runtime = $this->runtimeFactory->createForWorkspace($gitNotes, $sources->workspace);
            $snapshot = $this->runtimeFactory->collectSnapshot($runtime, $sources, $baselines);

            if ($dryRun) {
                $output->write($this->serializer->serializeSnapshot($snapshot));

                return Command::SUCCESS;
            }

            $this->noteRecorder->record(
                $runtime->storage,
                $snapshot,
                $commit,
                $runtime->ref,
                $runtime->remote,
                $gitNotes->fetch,
                $push,
                $output,
            );

            return Command::SUCCESS;
        });
    }
}
