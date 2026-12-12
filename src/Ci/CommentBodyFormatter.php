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
            $minimal = $prefix . $truncationNotice . "\n";

            return strlen($minimal) <= $maxReportBytes
                ? $minimal
                : mb_strcut($prefix . $truncationNotice, 0, $maxReportBytes, 'UTF-8');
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

            if ($openFence === null) {
                if (preg_match('/^ {0,3}(`{3,}|~{3,})(.*)$/', $normalizedLine, $matches) === 1) {
                    $fence = $matches[1];
                    $infoString = $matches[2];
                    $fenceChar = $fence[0];
                    if ($fenceChar === '~' || !str_contains($infoString, '`')) {
                        $openFence = ['char' => $fenceChar, 'length' => strlen($fence)];

                        continue;
                    }
                }

                $openMatches = preg_match_all('/<details\b[^>]*>/i', $normalizedLine);
                if (is_int($openMatches)) {
                    $openDetails += $openMatches;
                }

                $closeMatches = preg_match_all('/<\/details>/i', $normalizedLine);
                if (is_int($closeMatches)) {
                    $closeDetails += $closeMatches;
                }

                continue;
            }

            $closePattern = sprintf('/^ {0,3}%s{%d,}[ \t]*$/', preg_quote($openFence['char'], '/'), $openFence['length']);
            if (preg_match($closePattern, $normalizedLine) === 1) {
                $openFence = null;
            }
        }

        $closing = '';
        if ($openFence !== null) {
            $closing .= "\n" . str_repeat($openFence['char'], $openFence['length']);
        }

        if ($openDetails > $closeDetails) {
            $closing .= str_repeat("\n</details>", $openDetails - $closeDetails);
        }

        return $closing;
    }
}
