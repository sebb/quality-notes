<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Command;

use PHPUnit\Framework\TestCase;
use Sebb\QualityNotes\Coverage\CoverageSummary;
use Sebb\QualityNotes\Coverage\ItemMetrics;
use Sebb\QualityNotes\Git\GitNotesStorage;
use Sebb\QualityNotes\Snapshot\QualitySnapshot;
use Sebb\QualityNotes\Tests\Support\GitRepository;
use Sebb\QualityNotes\Tests\Support\TestContainerFactory;
use Symfony\Component\Console\Command\Command;

final class ReportCommandTest extends TestCase
{
    private GitRepository $git;
    private GitNotesStorage $storage;

    protected function setUp(): void
    {
        $this->git = GitRepository::create('quality-notes-report', withRemote: true);
        $this->storage = TestContainerFactory::createStorage($this->git->repoDir);
    }

    protected function tearDown(): void
    {
        $this->git->cleanup();
    }

    public function testOutputsHtmlAndMermaidAndWritesToFile(): void
    {
        $c1 = $this->git->commitFile('a.php', "<?php\n", 'First');
        $this->storage->recordNote(new QualitySnapshot(coverage: new CoverageSummary(new ItemMetrics(10, 7))), $c1);

        $c2 = $this->git->commitFile('b.php', "<?php\n", 'Second');
        $this->storage->recordNote(new QualitySnapshot(coverage: new CoverageSummary(new ItemMetrics(10, 9))), $c2);

        $tester = TestContainerFactory::createCommandTester('report', $this->storage);

        // Default fetch enabled (no --no-fetch)
        $exitFetch = $tester->execute([]);
        self::assertSame(Command::SUCCESS, $exitFetch);

        $exitHtml = $tester->execute(['--no-fetch' => true]);
        self::assertSame(Command::SUCCESS, $exitHtml);
        $html = $tester->getDisplay();
        self::assertStringContainsString('<!DOCTYPE html>', $html);
        self::assertStringContainsString('Quality Trends (main)', $html);
        self::assertStringContainsString('<svg class="chart-svg"', $html);

        $exitMermaid = $tester->execute(['--no-fetch' => true, '--format' => 'mermaid', '--title' => 'My Trends']);
        self::assertSame(Command::SUCCESS, $exitMermaid);
        $mermaid = $tester->getDisplay();
        self::assertStringContainsString('# My Trends', $mermaid);
        self::assertStringContainsString('xychart-beta', $mermaid);

        $outPath = $this->git->repoDir . '/out/trends.html';
        $exitFile = $tester->execute(['--no-fetch' => true, '--branch' => 'main', '--out' => $outPath]);
        self::assertSame(Command::SUCCESS, $exitFile);
        self::assertFileExists($outPath);
        self::assertStringContainsString('Trend report written to', $tester->getDisplay());

        // Detached HEAD falls back to "HEAD"
        $this->git->runGit(['checkout', '--detach', $c2]);
        $exitDetached = $tester->execute(['--no-fetch' => true]);
        self::assertSame(Command::SUCCESS, $exitDetached);
        self::assertStringContainsString('Quality Trends (HEAD)', $tester->getDisplay());
    }

    public function testFirstParentDefaultAndNoFirstParentFlagAndInvalidFormat(): void
    {
        $c1 = $this->git->commitFile('main.php', "<?php\n", 'Main 1');
        $this->storage->recordNote(new QualitySnapshot(coverage: new CoverageSummary(new ItemMetrics(10, 8))), $c1);

        $this->git->runGit(['checkout', '-b', 'feature']);
        $side = $this->git->commitFile('side.php', "<?php\n", 'Side commit');
        $this->storage->recordNote(new QualitySnapshot(coverage: new CoverageSummary(new ItemMetrics(10, 5))), $side);

        $this->git->runGit(['checkout', 'main']);
        $this->git->runGit(['merge', '--no-ff', 'feature', '-m', 'Merge feature']);

        $tester = TestContainerFactory::createCommandTester('report', $this->storage);

        // Default --first-parent skips the merged side commit
        $tester->execute(['--no-fetch' => true, '--format' => 'mermaid']);
        self::assertStringContainsString('2 commit(s) analyzed', $tester->getDisplay());
        self::assertStringContainsString('bar "Coverage" [80.00]', $tester->getDisplay());

        // --no-first-parent includes the merged side commit
        $tester->execute(['--no-fetch' => true, '--format' => 'mermaid', '--no-first-parent' => true]);
        self::assertStringContainsString('3 commit(s) analyzed', $tester->getDisplay());
        self::assertStringContainsString('line "Coverage" [50.00, 80.00]', $tester->getDisplay());

        // Invalid format fails cleanly
        $exitInvalid = $tester->execute(['--no-fetch' => true, '--format' => 'pdf']);
        self::assertSame(Command::FAILURE, $exitInvalid);
    }
}
