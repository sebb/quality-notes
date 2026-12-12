<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Debt;

use InvalidArgumentException;

abstract readonly class AbstractBaselineParser implements BaselineParserInterface
{
    public const int DEFAULT_MAX_FILE_BYTES = 16_777_216;

    public function __construct(
        protected int $maxFileBytes = self::DEFAULT_MAX_FILE_BYTES,
    ) {
    }

    protected function readBaselineFile(string $filePath, string $toolLabel, int $maxBytes = self::DEFAULT_MAX_FILE_BYTES): string
    {
        $size = is_file($filePath) ? @filesize($filePath) : false;
        if ($size === false) {
            throw new InvalidArgumentException(sprintf('%s baseline file "%s" does not exist or is not readable.', $toolLabel, $filePath));
        }

        if ($size > $maxBytes) {
            throw new InvalidArgumentException(sprintf('%s baseline file "%s" exceeds maximum allowed size of %d bytes.', $toolLabel, $filePath, $maxBytes));
        }

        $readLimit = $maxBytes < PHP_INT_MAX ? max(0, $maxBytes) + 1 : PHP_INT_MAX;
        $content = @file_get_contents($filePath, length: $readLimit);
        if ($content === false) {
            throw new InvalidArgumentException(sprintf('%s baseline file "%s" does not exist or is not readable.', $toolLabel, $filePath));
        }

        if (strlen($content) > $maxBytes) {
            throw new InvalidArgumentException(sprintf('%s baseline file "%s" exceeds maximum allowed size of %d bytes.', $toolLabel, $filePath, $maxBytes));
        }

        return $content;
    }

    protected function assertContentWithinLimit(string $content, string $sourceLabel, string $toolLabel, int $maxBytes = self::DEFAULT_MAX_FILE_BYTES): void
    {
        if (strlen($content) > $maxBytes) {
            throw new InvalidArgumentException(sprintf('%s baseline "%s" exceeds maximum allowed size of %d bytes.', $toolLabel, $sourceLabel, $maxBytes));
        }
    }

    /**
     * @param array<string, int> $items
     */
    protected function recordItemCount(int &$total, array &$items, ?string $key, int $count): void
    {
        $total += $count;

        if ($key !== null && $count > 0) {
            $items[$key] = ($items[$key] ?? 0) + $count;
        }
    }

    /**
     * @param array<string, int> $items
     */
    protected function buildToolSummary(int $total, array $items): ToolDebtSummary
    {
        ksort($items);

        return new ToolDebtSummary(total: $total, items: $items);
    }
}
