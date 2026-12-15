<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Command;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Sebb\QualityNotes\Report\ReportFileWriter;

final class ReportFileWriterAppendTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/quality-notes-writer-' . bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDir);
    }

    public function testAppendCreatesParentDirectoryAndAppendsSequentially(): void
    {
        $writer = new ReportFileWriter();
        $path = $this->tempDir . '/nested/step-summary.md';

        $writer->append($path, "First block\n", 'step summary');
        $writer->append($path, "Second block\n", 'step summary');

        self::assertFileExists($path);
        self::assertSame("First block\nSecond block\n", file_get_contents($path));
    }

    public function testAppendThrowsRuntimeExceptionWhenDirectoryCannotBeCreated(): void
    {
        $blockingFile = $this->tempDir . '/regular-file';
        file_put_contents($blockingFile, 'x');

        $writer = new ReportFileWriter();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(sprintf('Failed to create directory "%s/sub" for step summary.', $blockingFile));

        $writer->append($blockingFile . '/sub/summary.md', 'content', 'step summary');
    }

    public function testAppendThrowsRuntimeExceptionWhenTargetIsADirectory(): void
    {
        $writer = new ReportFileWriter();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(sprintf('Failed to append step summary to "%s".', $this->tempDir));

        $writer->append($this->tempDir, 'content', 'step summary');
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $items = scandir($dir);
        if ($items === false) {
            return;
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }

            $path = $dir . '/' . $item;
            if (is_dir($path)) {
                $this->removeDirectory($path);
            } else {
                unlink($path);
            }
        }

        rmdir($dir);
    }
}
