<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Ci;

final readonly class CommentBodyFormatter
{
    public function format(
        string $marker,
        string $markdownReport,
        int $maxReportBytes,
        string $truncationNotice,
    ): string {
        if ($maxReportBytes <= 0) {
            return '';
        }

        $prefix = $marker . "\n";
        $full = $prefix . $markdownReport;
        if (strlen($full) <= $maxReportBytes) {
            return $full;
        }

        $suffix = "\n" . $truncationNotice . "\n";
        $maxBodyBudget = $maxReportBytes - strlen($prefix) - strlen($suffix);
        if ($maxBodyBudget < 0) {
            return mb_strcut($prefix . $truncationNotice, 0, $maxReportBytes, 'UTF-8');
        }

        $truncated = '';
        $closingTags = '';
        $sliceBudget = $maxBodyBudget;

        for ($attempt = 0; $attempt < 8 && $sliceBudget > 0; ++$attempt) {
            $candidate = mb_strcut($markdownReport, 0, $sliceBudget, 'UTF-8');
            $lastNewline = strrpos($candidate, "\n");
            if ($lastNewline !== false) {
                $candidate = substr($candidate, 0, $lastNewline);
            }

            $candidateClosingTags = $this->buildClosingTags($candidate);
            $totalBytes = strlen($candidate) + strlen($candidateClosingTags);
            if ($totalBytes <= $maxBodyBudget) {
                $truncated = $candidate;
                $closingTags = $candidateClosingTags;
                break;
            }

            $sliceBudget -= max(1, $totalBytes - $maxBodyBudget);
        }

        if ($truncated === '') {
            return $prefix . $truncationNotice . "\n";
        }

        return $prefix . $truncated . $closingTags . $suffix;
    }

    private function buildClosingTags(string $markdown): string
    {
        /** @var ?array{char: string, length: int} $openFence */
        $openFence = null;
        $openDetails = 0;
        $closeDetails = 0;

        foreach (explode("\n", $markdown) as $line) {
            $normalizedLine = rtrim($line, "\r");

            if ($openFence !== null) {
                if ($this->isClosingFence($normalizedLine, $openFence)) {
                    $openFence = null;
                }

                continue;
            }

            $openFence = $this->matchOpeningFence($normalizedLine);
            if ($openFence !== null) {
                continue;
            }

            $openDetails += $this->countMatches($normalizedLine, '/<details\b[^>]*>/i');
            $closeDetails += $this->countMatches($normalizedLine, '#</details>#i');
        }

        return $this->composeClosingTags($openFence, $openDetails, $closeDetails);
    }

    /**
     * @return array{char: string, length: int}|null
     */
    private function matchOpeningFence(string $line): ?array
    {
        if (preg_match('/^ {0,3}(`{3,}|~{3,})(.*)$/', $line, $matches) !== 1) {
            return null;
        }

        $fence = $matches[1];
        $infoString = $matches[2];
        $fenceChar = $fence[0];
        if ($fenceChar !== '~' && str_contains($infoString, '`')) {
            return null;
        }

        return ['char' => $fenceChar, 'length' => strlen($fence)];
    }

    /**
     * @param array{char: string, length: int} $fence
     */
    private function isClosingFence(string $line, array $fence): bool
    {
        $closePattern = sprintf('/^ {0,3}%s{%d,}[ \t]*$/', preg_quote($fence['char'], '/'), $fence['length']);

        return preg_match($closePattern, $line) === 1;
    }

    private function countMatches(string $line, string $pattern): int
    {
        $matches = preg_match_all($pattern, $line);

        return is_int($matches) ? $matches : 0;
    }

    /**
     * @param array{char: string, length: int}|null $fence
     */
    private function composeClosingTags(?array $fence, int $openDetails, int $closeDetails): string
    {
        $closing = '';
        if ($fence !== null) {
            $closing .= "\n" . str_repeat($fence['char'], $fence['length']);
        }

        if ($openDetails > $closeDetails) {
            $closing .= str_repeat("\n</details>", $openDetails - $closeDetails);
        }

        return $closing;
    }
}
