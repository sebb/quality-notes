<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Debt;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Sebb\QualityNotes\Debt\BaselineDebtCollector;
use Sebb\QualityNotes\Debt\PhpStanBaselineParser;
use Sebb\QualityNotes\Debt\PsalmBaselineParser;
use Symfony\Component\Process\Process;

final class BaselineDebtCollectorTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/quality-notes-debt-collector-' . bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0777, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tempDir)) {
            (new Process(['rm', '-rf', $this->tempDir]))->run();
        }
    }

    public function testThrowsOnDuplicateParserSlug(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Duplicate baseline parser registered for tool "psalm".');

        new BaselineDebtCollector([
            new PsalmBaselineParser(),
            new PsalmBaselineParser(),
        ]);
    }

    public function testCollectsFromFilesAcrossToolsAndThrowsOnUnknownTool(): void
    {
        $collector = new BaselineDebtCollector([
            new PsalmBaselineParser(),
            new PhpStanBaselineParser(),
        ]);

        self::assertNull($collector->collectFromFiles([]));
        self::assertNull($collector->collectFromFiles(['phpstan' => [], 'psalm' => []]));

        $phpstan1 = $this->tempDir . '/phpstan-a.neon';
        $phpstan2 = $this->tempDir . '/phpstan-b.neon';
        $psalm = $this->tempDir . '/psalm.xml';

        file_put_contents($phpstan1, "parameters:\n    ignoreErrors:\n        - { message: '#a#', count: 2, path: src/A.php }\n");
        file_put_contents($phpstan2, "parameters:\n    ignoreErrors:\n        - { message: '#b#', count: 1, path: src/A.php }\n");
        file_put_contents($psalm, "<files><file src=\"src/B.php\"><MixedAssignment><code>\$b</code></MixedAssignment></file></files>\n");

        $debt = $collector->collectFromFiles([
            'psalm' => [$psalm],
            'phpstan' => [$phpstan1, $phpstan2],
        ], $this->tempDir);

        self::assertNotNull($debt);
        self::assertSame(4, $debt->total);
        self::assertSame(['phpstan', 'psalm'], array_keys($debt->tools));
        self::assertSame(['src/A.php' => 3], $debt->tools['phpstan']->items);
        self::assertSame(['src/B.php' => 1], $debt->tools['psalm']->items);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('No baseline parser registered for tool "deptrac".');
        $collector->collectFromFiles(['deptrac' => ['deptrac-baseline.yaml']]);
    }

    public function testCollectsFromLoaderSupportingIncludesMissingFilesAndUnknownTool(): void
    {
        $collector = new BaselineDebtCollector([
            new PhpStanBaselineParser(),
            new PsalmBaselineParser(),
        ]);

        $blobs = [
            'phpstan-baseline.neon' => "includes:\n    - extra.neon\nparameters:\n    ignoreErrors:\n        - { message: '#a#', count: 2, path: src/A.php }\n",
            'extra.neon' => "parameters:\n    ignoreErrors:\n        - { message: '#b#', count: 1, path: src/B.php }\n",
            'psalm-baseline.xml' => "<files><file src=\"src/C.php\"><UnusedVariable occurrences=\"3\"/></file></files>\n",
        ];
        $loader = static fn (string $path): ?string => $blobs[$path] ?? null;

        self::assertNull($collector->collectFromLoader(['phpstan' => []], $loader));
        self::assertNull($collector->collectFromLoader(['psalm' => ['missing.xml']], $loader));

        $debt = $collector->collectFromLoader([
            'phpstan' => ['phpstan-baseline.neon'],
            'psalm' => ['missing.xml', 'psalm-baseline.xml'],
        ], $loader);

        self::assertNotNull($debt);
        self::assertSame(6, $debt->total);
        self::assertSame(['src/A.php' => 2, 'src/B.php' => 1], $debt->tools['phpstan']->items);
        self::assertSame(['src/C.php' => 3], $debt->tools['psalm']->items);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('No baseline parser registered for tool "unknown".');
        $collector->collectFromLoader(['unknown' => ['file.txt']], $loader);
    }
}
