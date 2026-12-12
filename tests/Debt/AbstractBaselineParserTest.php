<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Debt;

use Closure;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Sebb\QualityNotes\Debt\AbstractBaselineParser;
use Sebb\QualityNotes\Debt\ToolDebtSummary;

final class AbstractBaselineParserTest extends TestCase
{
    public function testReadBaselineFileRejectsUnreadableFileAndStreamExceedingMaxBytesAfterStat(): void
    {
        $scheme = 'qntest' . bin2hex(random_bytes(4));
        $wrapper = new class {
            public mixed $context = null;

            private string $data = '';

            private int $offset = 0;

            /**
             * @return array<int|string, int>|false
             */
            public function url_stat(string $path, int $flags): array|false
            {
                $host = parse_url($path, PHP_URL_HOST);
                $size = match ($host) {
                    'unreadable', 'growing' => 8,
                    'valid' => 5,
                    default => null,
                };

                if ($size === null) {
                    return false;
                }

                return $this->buildStat($size);
            }

            public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
            {
                $host = parse_url($path, PHP_URL_HOST);
                if ($host === 'unreadable') {
                    return false;
                }

                $this->data = match ($host) {
                    'growing' => str_repeat('#', 16),
                    'valid' => 'hello',
                    default => '',
                };
                $this->offset = 0;

                return $this->data !== '';
            }

            public function stream_read(int $count): string
            {
                $chunk = substr($this->data, $this->offset, $count);
                $this->offset += strlen($chunk);

                return $chunk;
            }

            public function stream_eof(): bool
            {
                return $this->offset >= strlen($this->data);
            }

            public function stream_stat(): false
            {
                return false;
            }

            /**
             * @return array<int|string, int>
             */
            private function buildStat(int $size): array
            {
                $stat = [
                    0 => 0,
                    1 => 0,
                    2 => 0o100644,
                    3 => 1,
                    4 => 0,
                    5 => 0,
                    6 => 0,
                    7 => $size,
                    8 => 0,
                    9 => 0,
                    10 => 0,
                    11 => -1,
                    12 => -1,
                    'dev' => 0,
                    'ino' => 0,
                    'mode' => 0o100644,
                    'nlink' => 1,
                    'uid' => 0,
                    'gid' => 0,
                    'rdev' => 0,
                    'size' => $size,
                    'atime' => 0,
                    'mtime' => 0,
                    'ctime' => 0,
                    'blksize' => -1,
                    'blocks' => -1,
                ];

                return $stat;
            }
        };

        self::assertTrue(stream_wrapper_register($scheme, $wrapper::class));

        try {
            $parser = new readonly class(maxFileBytes: 8) extends AbstractBaselineParser {
                public function toolSlug(): string
                {
                    return 'test';
                }

                public function parseFile(string $filePath, ?string $workspaceRoot = null): ToolDebtSummary
                {
                    $content = $this->readBaselineFile($filePath, 'Test', $this->maxFileBytes);

                    return new ToolDebtSummary(total: strlen($content), items: []);
                }

                /**
                 * @param ?Closure(string): ?string $includeLoader
                 */
                public function parseContent(string $content, string $baselineRelativePath, ?Closure $includeLoader = null): ToolDebtSummary
                {
                    return new ToolDebtSummary(total: 0, items: []);
                }
            };

            self::assertSame(5, $parser->parseFile($scheme . '://valid')->total);

            try {
                $parser->parseFile($scheme . '://unreadable');
                self::fail('Expected InvalidArgumentException when file_get_contents fails after stat.');
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('does not exist or is not readable', $e->getMessage());
            }

            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('exceeds maximum allowed size of 8 bytes');
            $parser->parseFile($scheme . '://growing');
        } finally {
            stream_wrapper_unregister($scheme);
        }
    }
}
