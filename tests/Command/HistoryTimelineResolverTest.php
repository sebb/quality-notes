<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Command;

use PHPUnit\Framework\TestCase;
use Sebb\QualityNotes\Command\HistoryTimelineResolver;
use Sebb\QualityNotes\Coverage\CoverageSummary;
use Sebb\QualityNotes\Coverage\ItemMetrics;
use Sebb\QualityNotes\Debt\DebtSummary;
use Sebb\QualityNotes\Debt\ToolDebtSummary;
use Sebb\QualityNotes\Git\HistoryEntry;
use Sebb\QualityNotes\Snapshot\QualitySnapshot;
use Sebb\QualityNotes\Tests\Support\GitRepository;
use Sebb\QualityNotes\Tests\Support\TestContainerFactory;

final class HistoryTimelineResolverTest extends TestCase
{
    private GitRepository $git;

    protected function setUp(): void
    {
        $this->git = GitRepository::create('quality-notes-timeline-resolver');
    }

    protected function tearDown(): void
    {
        $this->git->cleanup();
    }

    public function testResolveDefaultsCoverageColumnWhenNoNotesExist(): void
    {
        $sha = $this->git->commitFile('a.txt', "a\n", 'Commit A');
        $storage = TestContainerFactory::createStorage($this->git->repoDir);

        $resolver = new HistoryTimelineResolver();
        $timeline = $resolver->resolve(
            [new HistoryEntry($sha, substr($sha, 0, 7), 'Commit A', '2026-01-01', null)],
            $storage,
            'quality',
        );

        self::assertTrue($timeline->hasCoverage);
        self::assertFalse($timeline->hasComplexity);
        self::assertFalse($timeline->hasTypes);
        self::assertFalse($timeline->hasDebt);
        self::assertCount(1, $timeline->rows);
        self::assertNull($timeline->rows[0]->previousCoverage);
    }

    public function testResolveWalksInMemoryAndFallsBackToExternalStorageCache(): void
    {
        $storage = TestContainerFactory::createStorage($this->git->repoDir);

        $shaBase = $this->git->commitSnapshot(
            $storage,
            'c1.txt',
            'External base',
            new QualitySnapshot(
                coverage: new CoverageSummary(new ItemMetrics(100, 70)),
                debt: new DebtSummary(tools: ['phpstan' => new ToolDebtSummary(total: 10)]),
            ),
        );
        $shaGap = $this->git->commitFile('c2.txt', "gap\n", 'External gap');
        $shaHead1 = $this->git->commitSnapshot(
            $storage,
            'c3.txt',
            'In-window 1',
            new QualitySnapshot(debt: new DebtSummary(tools: ['phpstan' => new ToolDebtSummary(total: 8)])),
        );
        $shaHead2 = $this->git->commitSnapshot(
            $storage,
            'c4.txt',
            'In-window 2',
            new QualitySnapshot(coverage: new CoverageSummary(new ItemMetrics(100, 85))),
        );

        // Only pass shaHead2 -> shaHead1 to resolve(); both shaHead1 (debt) and shaHead2 (coverage) must resolve shaBase externally via $shaGap
        $entries = [
            new HistoryEntry($shaHead2, substr($shaHead2, 0, 7), 'In-window 2', '2026-01-04', $storage->readNote($shaHead2), $shaHead1),
            new HistoryEntry($shaHead1, substr($shaHead1, 0, 7), 'In-window 1', '2026-01-03', $storage->readNote($shaHead1), $shaGap),
        ];

        $timeline = (new HistoryTimelineResolver())->resolve($entries, $storage, 'quality');

        self::assertTrue($timeline->hasCoverage);
        self::assertFalse($timeline->hasComplexity);
        self::assertFalse($timeline->hasTypes);
        self::assertTrue($timeline->hasDebt);
        self::assertCount(2, $timeline->rows);

        self::assertSame(70.0, $timeline->rows[0]->previousCoverage?->project->percentage);
        self::assertNull($timeline->rows[0]->previousDebt);
        self::assertNull($timeline->rows[1]->previousCoverage);
        self::assertSame(10, $timeline->rows[1]->previousDebt?->total);
        self::assertNotSame('', $shaBase);
    }
}
