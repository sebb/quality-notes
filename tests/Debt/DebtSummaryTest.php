<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Debt;

use PHPUnit\Framework\TestCase;
use Sebb\QualityNotes\Debt\DebtSummary;
use Sebb\QualityNotes\Debt\ToolDebtSummary;

final class DebtSummaryTest extends TestCase
{
    public function testToolDebtSummaryAddCombinesTotalsAndSortsItems(): void
    {
        $a = new ToolDebtSummary(total: 4, items: ['src/B.php' => 2, 'src/A.php' => 1]);
        $b = new ToolDebtSummary(total: 5, items: ['src/A.php' => 3, 'src/C.php' => 2]);

        $combined = $a->add($b);

        self::assertSame(9, $combined->total);
        self::assertSame(['src/A.php' => 4, 'src/B.php' => 2, 'src/C.php' => 2], $combined->items);
    }

    public function testCombinedItemsAggregatesAcrossToolsAndSorts(): void
    {
        $debt = new DebtSummary(tools: [
            'phpstan' => new ToolDebtSummary(total: 5, items: ['src/B.php' => 2, 'src/A.php' => 2]),
            'psalm' => new ToolDebtSummary(total: 3, items: ['src/A.php' => 1, 'src/C.php' => 2]),
        ]);

        self::assertSame(8, $debt->total);
        self::assertSame(['src/A.php' => 3, 'src/B.php' => 2, 'src/C.php' => 2], $debt->combinedItems());
    }

    public function testMergePreservesDistinctToolsAndReplacesSameTool(): void
    {
        $existing = new DebtSummary(tools: [
            'phpstan' => new ToolDebtSummary(total: 10, items: ['src/A.php' => 10]),
            'psalm' => new ToolDebtSummary(total: 4, items: ['src/B.php' => 4]),
        ]);

        $incoming = new DebtSummary(tools: [
            'phpstan' => new ToolDebtSummary(total: 7, items: ['src/A.php' => 7]),
            'deptrac' => new ToolDebtSummary(total: 2, items: ['App\\Foo' => 2]),
        ]);

        $merged = $existing->merge($incoming);

        self::assertSame(13, $merged->total);
        self::assertSame(['deptrac', 'phpstan', 'psalm'], array_keys($merged->tools));
        self::assertSame(7, $merged->tools['phpstan']->total);
        self::assertSame(4, $merged->tools['psalm']->total);
        self::assertSame(2, $merged->tools['deptrac']->total);
    }
}
