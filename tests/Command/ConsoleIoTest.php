<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Command;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Sebb\QualityNotes\Ci\CiProvider;
use Sebb\QualityNotes\Command\ConsoleIo;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\ConsoleOutput;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\ConsoleSectionOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Output\StreamOutput;

final class ConsoleIoTest extends TestCase
{
    public function testErrorOutputSeparatesStderrForConsoleOutputAndFallsBackForStreamOutput(): void
    {
        $io = new ConsoleIo();

        $consoleOutput = new ConsoleOutput();
        self::assertSame($consoleOutput->getErrorOutput(), $io->errorOutput($consoleOutput));

        $stream = fopen('php://memory', 'rw');
        self::assertIsResource($stream);
        $streamOutput = new StreamOutput($stream);
        self::assertSame($streamOutput, $io->errorOutput($streamOutput));
        fclose($stream);
    }

    public function testErrorAndWarningWriteToErrorOutputOnly(): void
    {
        $io = new ConsoleIo();

        $stderr = new BufferedOutput();
        $consoleOutput = $this->createFakeConsoleOutput($stderr);
        $io->error($consoleOutput, 'Something broke');
        $io->warning($consoleOutput, 'Standard warning');
        $io->warning($consoleOutput, "100% bad\nline2\rline3", CiProvider::GitHub);

        self::assertSame('', $consoleOutput->fetch());
        $stderrText = $stderr->fetch();
        self::assertStringContainsString('Something broke', $stderrText);
        self::assertStringContainsString('Warning: Standard warning', $stderrText);
        self::assertStringContainsString('::warning::100%25 bad%0Aline2%0Dline3', $stderrText);
    }

    public function testWarningFallsBackToStreamOutput(): void
    {
        $io = new ConsoleIo();
        $buffered = new BufferedOutput();

        $io->error($buffered, 'Buffered error');
        $io->warning($buffered, 'Buffered warning');
        $io->warning($buffered, '50% drop', CiProvider::GitHub);

        $content = $buffered->fetch();
        self::assertStringContainsString('Buffered error', $content);
        self::assertStringContainsString('Warning: Buffered warning', $content);
        self::assertStringContainsString('::warning::50%25 drop', $content);
    }

    public function testRunConvertsThrowableToFailureOnErrorOutputAndPreservesSuccessReturnCode(): void
    {
        $io = new ConsoleIo();

        $stderr = new BufferedOutput();
        $consoleOutput = $this->createFakeConsoleOutput($stderr);
        $passedErrorOutput = null;
        $successExit = $io->run($consoleOutput, static function (OutputInterface $errorOutput) use (&$passedErrorOutput): int {
            $passedErrorOutput = $errorOutput;

            return Command::SUCCESS;
        });

        self::assertSame(Command::SUCCESS, $successExit);
        self::assertSame($stderr, $passedErrorOutput);
        self::assertSame('', $consoleOutput->fetch());
        self::assertSame('', $stderr->fetch());

        $failureExit = $io->run($consoleOutput, static function (): int {
            throw new RuntimeException('Boom inside callback');
        });

        self::assertSame(Command::FAILURE, $failureExit);
        self::assertSame('', $consoleOutput->fetch());
        self::assertStringContainsString('Boom inside callback', $stderr->fetch());
    }

    private function createFakeConsoleOutput(BufferedOutput $stderr): BufferedOutput&ConsoleOutputInterface
    {
        return new class($stderr) extends BufferedOutput implements ConsoleOutputInterface {
            public function __construct(private BufferedOutput $stderr)
            {
                parent::__construct();
            }

            public function getErrorOutput(): OutputInterface
            {
                return $this->stderr;
            }

            public function setErrorOutput(OutputInterface $error): void
            {
                if ($error instanceof BufferedOutput) {
                    $this->stderr = $error;
                }
            }

            public function section(): ConsoleSectionOutput
            {
                throw new RuntimeException('Not implemented in test double.');
            }
        };
    }
}
