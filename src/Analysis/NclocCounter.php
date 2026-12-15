<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Analysis;

use PhpToken;

final readonly class NclocCounter
{
    public function count(string $code): int
    {
        $lines = [];
        foreach (PhpToken::tokenize($code) as $token) {
            if (in_array($token->id, [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG, T_CLOSE_TAG], true)) {
                continue;
            }

            if ($token->id === T_INLINE_HTML) {
                foreach (explode("\n", $token->text) as $offset => $htmlLine) {
                    if (trim($htmlLine) !== '') {
                        $lines[$token->line + $offset] = true;
                    }
                }

                continue;
            }

            $newlineCount = substr_count($token->text, "\n");
            for ($offset = 0; $offset <= $newlineCount; ++$offset) {
                $lines[$token->line + $offset] = true;
            }
        }

        return count($lines);
    }
}
