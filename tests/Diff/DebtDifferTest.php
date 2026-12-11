<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Diff;

use PHPUnit\Framework\TestCase;
use Sebb\QualityNotes\Debt\DebtSummary;
use Sebb\QualityNotes\Debt\ToolDebtSummary;
use Sebb\QualityNotes\Diff\DebtDiffer;
use Sebb\QualityNotes\Diff\ItemChangeType;

final class DebtDifferTest extends TestCase
{
    public function testDiffWithoutBaseline(): void
    {
        $current = new DebtSummary(tools: [
            'phpstan' => new ToolDebtSummary(total: 5, items: ['src/A.php' => 5]),
        ]);

        $diff = (new DebtDiffer())->diff($current);

        self::assertNull($diff->baseline);
        self::assertNull($diff->projectDelta);
        self::assertSame([], $diff->toolDeltas);
        self::assertSame([], $diff->changedItems);
    }

    public function testDiffComputesAddedModifiedRemovedAndToolDeltas(): void
    {
        $baseline = new DebtSummary(tools: [
            'phpstan' => new ToolDebtSummary(total: 10, items: [
                'src/Cleared.php' => 3,
                'src/Modified.php' => 4,
                'src/Unchanged.php' => 3,
            ]),
        ]);

        $current = new DebtSummary(tools: [
            'phpstan' => new ToolDebtSummary(total: 12, items: [
                'src/Added.php' => 3,
                'src/Modified.php' => 6,
                'src/Unchanged.php' => 3,
            ]),
        ]);

        $diff = (new DebtDiffer())->diff($current, $baseline, 'abc1234', commitsBehindTarget: 1);

        self::assertSame(2, $diff->projectDelta);
        self::assertSame(['phpstan' => 2], $diff->toolDeltas);
        self::assertSame('abc1234', $diff->baselineCommit);
        self::assertSame(1, $diff->commitsBehindTarget);
        self::assertCount(3, $diff->changedItems);

        self::assertSame(ItemChangeType::Added, $diff->changedItems['src/Added.php']->type);
        self::assertSame(3, $diff->changedItems['src/Added.php']->delta);

        self::assertSame(ItemChangeType::Removed, $diff->changedItems['src/Cleared.php']->type);
        self::assertSame(-3, $diff->changedItems['src/Cleared.php']->delta);

        self::assertSame(ItemChangeType::Modified, $diff->changedItems['src/Modified.php']->type);
        self::assertSame(2, $diff->changedItems['src/Modified.php']->delta);
    }

    public function testDiffScopesBaselineToToolsPresentInCurrent(): void
    {
        $baseline = new DebtSummary(tools: [
            'phpstan' => new ToolDebtSummary(total: 5, items: ['src/A.php' => 5]),
            'psalm' => new ToolDebtSummary(total: 8, items: ['src/B.php' => 8]),
        ]);

        $currentPhpStanOnly = new DebtSummary(tools: [
            'phpstan' => new ToolDebtSummary(total: 4, items: ['src/A.php' => 4]),
        ]);

        $diff = (new DebtDiffer())->diff($currentPhpStanOnly, $baseline, 'def5678');

        self::assertNotNull($diff->baseline);
        self::assertSame(5, $diff->baseline->total);
        self::assertSame(-1, $diff->projectDelta);
        self::assertSame(['phpstan' => -1], $diff->toolDeltas);
        self::assertArrayNotHasKey('src/B.php', $diff->changedItems);

        $currentOtherTool = new DebtSummary(tools: [
            'deptrac' => new ToolDebtSummary(total: 2, items: ['App\\Foo' => 2]),
        ]);

        $noMatchDiff = (new DebtDiffer())->diff($currentOtherTool, $baseline, 'def5678');
        self::assertNull($noMatchDiff->baseline);
        self::assertNull($noMatchDiff->projectDelta);
    }
}
