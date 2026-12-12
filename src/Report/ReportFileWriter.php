<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Report;

use RuntimeException;

final readonly class ReportFileWriter
{
    public function write(string $path, string $content, string $label = 'report'): void
    {
        $this->writeContent($path, $content, $label, 0, 'write');
    }

    public function append(string $path, string $content, string $label = 'report'): void
    {
        $this->writeContent($path, $content, $label, FILE_APPEND, 'append');
    }

    private function writeContent(string $path, string $content, string $label, int $flags, string $verb): void
    {
        $directory = dirname($path);
        if ($directory !== '' && $directory !== '.' && !is_dir($directory) && !@mkdir($directory, 0777, true) && !is_dir($directory)) {
            throw new RuntimeException(sprintf('Failed to create directory "%s" for %s.', $directory, $label));
        }

        if (@file_put_contents($path, $content, $flags) === false) {
            throw new RuntimeException(sprintf('Failed to %s %s to "%s".', $verb, $label, $path));
        }
    }
}
