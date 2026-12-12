<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Command;

use Sebb\QualityNotes\Command\Input\GitNotesInput;
use Sebb\QualityNotes\Command\Input\HistoryTargetInput;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\MapInput;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'history',
    description: 'Display recent commits or a commit range alongside their quality evolution.',
)]
final readonly class HistoryCommand
{
    public function __construct(
        private ConsoleIo $io,
        private CommandRuntimeFactory $runtimeFactory,
        private HistoryTimelineResolver $timelineResolver,
        private HistoryTableFormatter $tableFormatter,
    ) {
    }

    public function __invoke(
        OutputInterface $output,
        #[MapInput]
        HistoryTargetInput $targetInput,
        #[MapInput]
        GitNotesInput $gitNotes,
    ): int {
        return $this->io->run($output, function () use ($output, $targetInput, $gitNotes): int {
            $runtime = $this->runtimeFactory->createForHistory($gitNotes);
            $target = HistoryTarget::fromInput($targetInput);

            if ($gitNotes->fetch) {
                $runtime->storage->fetchNotes($runtime->ref, $runtime->remote);
            }

            $entries = $runtime->storage->getHistory($target->limit, $target->revisionRange, $runtime->ref);
            if ($entries === []) {
                $output->writeln('<comment>No commits found.</comment>');

                return Command::SUCCESS;
            }

            $timeline = $this->timelineResolver->resolve($entries, $runtime->storage, $runtime->ref);
            $this->tableFormatter->render($timeline, $output);

            return Command::SUCCESS;
        });
    }
}
