<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Command;

use Sebb\QualityNotes\Ci\CiProvider;
use Sebb\QualityNotes\Report\GitHubAnnotationsFormatter;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

final readonly class ConsoleIo
{
    public function errorOutput(OutputInterface $output): OutputInterface
    {
        return $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
    }

    public function error(OutputInterface $output, string $message): void
    {
        $this->errorOutput($output)->writeln(sprintf('<error>%s</error>', $message));
    }

    public function warning(OutputInterface $output, string $message, ?CiProvider $provider = null): void
    {
        $errorOutput = $this->errorOutput($output);

        if ($provider === CiProvider::GitHub) {
            $errorOutput->writeln(
                sprintf('::warning::%s', GitHubAnnotationsFormatter::escapeData($message)),
                OutputInterface::OUTPUT_RAW,
            );

            return;
        }

        $errorOutput->writeln(sprintf('<comment>Warning: %s</comment>', $message));
    }

    /**
     * @param callable(OutputInterface): int $callback
     */
    public function run(OutputInterface $output, callable $callback): int
    {
        $errorOutput = $this->errorOutput($output);

        try {
            return $callback($errorOutput);
        } catch (Throwable $e) {
            $errorOutput->writeln(sprintf('<error>%s</error>', $e->getMessage()));

            return Command::FAILURE;
        }
    }
}
