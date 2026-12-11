<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Debt;

use Symfony\Component\Serializer\Attribute\Ignore;

final readonly class DebtSummary
{
    public int $total;

    /**
     * @param array<string, ToolDebtSummary> $tools
     */
    public function __construct(
        public array $tools = [],
        ?int $total = null,
    ) {
        $this->total = $total ?? self::sumToolTotals($tools);
    }

    /**
     * @return array<string, int>
     */
    #[Ignore]
    public function combinedItems(): array
    {
        $items = [];

        foreach ($this->tools as $toolSummary) {
            foreach ($toolSummary->items as $key => $count) {
                $items[$key] = ($items[$key] ?? 0) + $count;
            }
        }

        ksort($items);

        return $items;
    }

    public function merge(self $incoming): self
    {
        $mergedTools = array_replace($this->tools, $incoming->tools);
        ksort($mergedTools);

        return new self(tools: $mergedTools);
    }

    /**
     * @param array<string, ToolDebtSummary> $tools
     */
    private static function sumToolTotals(array $tools): int
    {
        $total = 0;

        foreach ($tools as $toolSummary) {
            $total += $toolSummary->total;
        }

        return $total;
    }
}
