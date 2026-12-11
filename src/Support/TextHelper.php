<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Support;

final readonly class TextHelper
{
    private const string UTF8_BOM = "\xEF\xBB\xBF";

    public static function stripUtf8Bom(string $content): string
    {
        return str_starts_with($content, self::UTF8_BOM)
            ? substr($content, strlen(self::UTF8_BOM))
            : $content;
    }
}
