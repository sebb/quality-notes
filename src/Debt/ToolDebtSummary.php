<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Debt;

final readonly class ToolDebtSummary
{
    /**
     * @param array<string, int> $items Sorted map of normalized repository-relative file path (or FQCN) to ignored count
     */
    public function __construct(
        public int $total,
        public array $items = [],
    ) {
    }

    public function add(self $other): self
    {
        $items = $this->items;

        foreach ($other->items as $key => $count) {
            $items[$key] = ($items[$key] ?? 0) + $count;
        }

        ksort($items);

        return new self(
            total: $this->total + $other->total,
            items: $items,
        );
    }
}
