<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Debt;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Sebb\QualityNotes\Debt\DeptracBaselineParser;
use Symfony\Component\Process\Process;

final class DeptracBaselineParserTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/quality-notes-deptrac-' . bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0777, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tempDir)) {
            (new Process(['rm', '-rf', $this->tempDir]))->run();
        }
    }

    public function testToolSlugIsDeptrac(): void
    {
        self::assertSame('deptrac', (new DeptracBaselineParser())->toolSlug());
    }

    public function testParsesDeptracV2AndLegacyV1BaselinesAndNormalizesFqcnKeys(): void
    {
        $v2Path = $this->tempDir . '/deptrac.baseline.yaml';
        $v2Yaml = <<<'YAML'
            parameters:
              paths:
                - ./src
            deptrac:
              skip_violations:
                \App\Controller\OrderController:
                  - App\Infrastructure\Db
                  - App\Infrastructure\Mailer
                App\Controller\OrderController:
                  - App\Infrastructure\Cache
                App\Domain\EmptyList: []
                App\Domain\NullTargets: null
            YAML;
        file_put_contents($v2Path, $v2Yaml);

        $v2Summary = (new DeptracBaselineParser())->parseFile($v2Path);

        self::assertSame(3, $v2Summary->total);
        self::assertSame([
            'App\Controller\OrderController' => 3,
        ], $v2Summary->items);

        $v1Yaml = <<<'YAML'
            parameters:
              skip_violations:
                \App\Legacy\Service:
                  - App\Legacy\Helper
                App\Legacy\Worker:
                  - App\Legacy\RepoA
                  - App\Legacy\RepoB
            YAML;

        $v1Summary = (new DeptracBaselineParser())->parseContent($v1Yaml, 'deptrac-baseline.yaml');

        self::assertSame(3, $v1Summary->total);
        self::assertSame([
            'App\Legacy\Service' => 1,
            'App\Legacy\Worker' => 2,
        ], $v1Summary->items);
    }

    public function testStripsUtf8BomAndHandlesEmptyOrCommentOnlyYaml(): void
    {
        $parser = new DeptracBaselineParser();

        $emptySummary = $parser->parseContent("\xEF\xBB\xBF# empty baseline\n", 'deptrac.baseline.yaml');
        self::assertSame(0, $emptySummary->total);
        self::assertSame([], $emptySummary->items);

        $noViolations = $parser->parseContent("deptrac:\n  skip_violations: []\n", 'deptrac.baseline.yaml');
        self::assertSame(0, $noViolations->total);
        self::assertSame([], $noViolations->items);

        $emptyMap = $parser->parseContent("{}\n", 'deptrac.baseline.yaml');
        self::assertSame(0, $emptyMap->total);
        self::assertSame([], $emptyMap->items);
    }

    public function testNormalizesFileTokenOriginKeys(): void
    {
        $baselinePath = $this->tempDir . '/deptrac.baseline.yaml';
        $absFile = $this->tempDir . '/src/Bootstrap.php';
        $yaml = <<<YAML
            deptrac:
              skip_violations:
                /src/Extension/Propagator/B3/_register.php:
                  - App\\Container
                "{$absFile}":
                  - App\\Kernel
                  - App\\Config
            YAML;
        file_put_contents($baselinePath, $yaml);

        $summary = (new DeptracBaselineParser())->parseFile($baselinePath, $this->tempDir);

        self::assertSame(3, $summary->total);
        self::assertSame([
            'src/Bootstrap.php' => 2,
            'src/Extension/Propagator/B3/_register.php' => 1,
        ], $summary->items);
    }

    public function testThrowsWhenFileIsMissingOrDirectory(): void
    {
        $parser = new DeptracBaselineParser();

        try {
            $parser->parseFile($this->tempDir . '/missing.yaml');
            self::fail('Expected InvalidArgumentException for missing file.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('does not exist or is not readable', $e->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('does not exist or is not readable');
        $parser->parseFile($this->tempDir);
    }

    public function testThrowsOnMalformedYamlOrInvalidStructure(): void
    {
        $parser = new DeptracBaselineParser();

        $cases = [
            ["deptrac:\n  skip_violations: [unclosed\n", 'Invalid YAML in Deptrac baseline'],
            ["\"scalar\"\n", 'must decode to a YAML map'],
            ["- a\n- b\n", 'must decode to a YAML map'],
            ["deptrac: invalid\n", 'must have a "deptrac" map'],
            ["parameters: invalid\n", 'must have a "parameters" map'],
            ["deptrac:\n  skip_violations: invalid\n", 'must have a "skip_violations" map'],
            ["deptrac:\n  skip_violations:\n    0:\n      - App\\Bar\n", 'Invalid originating class key'],
            ["deptrac:\n  skip_violations:\n    '\\\\':\n      - App\\Bar\n", 'Invalid originating class key'],
            ["deptrac:\n  skip_violations:\n    '/':\n      - App\\Bar\n", 'Invalid originating class key'],
            ["deptrac:\n  skip_violations:\n    App\\Foo: invalid\n", 'Invalid target dependency list'],
            ["deptrac:\n  skip_violations:\n    App\\Foo:\n      - ''\n", 'Invalid target dependency entry'],
        ];

        foreach ($cases as [$yaml, $expectedMessage]) {
            try {
                $parser->parseContent($yaml, 'deptrac.baseline.yaml');
                self::fail(sprintf('Expected InvalidArgumentException containing "%s".', $expectedMessage));
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString($expectedMessage, $e->getMessage());
            }
        }
    }

    public function testClassifiesWindowsPathsAsFileTokensWhilePreservingFqcns(): void
    {
        $baselinePath = $this->tempDir . '/deptrac-windows.yaml';
        $yaml = <<<'YAML'
            deptrac:
              skip_violations:
                'C:\repo\src\Bootstrap.php':
                  - App\Kernel
                'src\Bootstrap.php':
                  - App\Config
                '.\src\Relative.php':
                  - App\Logger
                '..\other\Bootstrap.PHP':
                  - App\Router
                'C:\repo\src\bootstrap':
                  - App\Console
                '\App\Foo':
                  - App\Bar
                'App\Foo':
                  - App\Baz
            YAML;
        file_put_contents($baselinePath, $yaml);

        $summary = (new DeptracBaselineParser())->parseFile($baselinePath, 'C:\\repo');

        self::assertSame(7, $summary->total);
        self::assertSame([
            '../other/Bootstrap.PHP' => 1,
            'App\Foo' => 2,
            'src/Bootstrap.php' => 2,
            'src/Relative.php' => 1,
            'src/bootstrap' => 1,
        ], $summary->items);
    }

    public function testTreatsExtensionlessUncPathsAsFileTokens(): void
    {
        $baselinePath = $this->tempDir . '/deptrac-unc.yaml';
        $yaml = <<<'YAML'
            deptrac:
              skip_violations:
                '\\server\share\src\Bootstrap':
                  - App\Kernel
                '\\server\share\src\Bootstrap.php':
                  - App\Config
                '\\server\share\src\Deep\Worker':
                  - App\Console
            YAML;
        file_put_contents($baselinePath, $yaml);

        $summary = (new DeptracBaselineParser())->parseFile($baselinePath, '\\\\server\\share');

        self::assertSame(3, $summary->total);
        self::assertSame([
            'src/Bootstrap' => 1,
            'src/Bootstrap.php' => 1,
            'src/Deep/Worker' => 1,
        ], $summary->items);
    }

    public function testRejectsOversizedBaselineFileAndContent(): void
    {
        $parser = new DeptracBaselineParser(maxFileBytes: 32);

        $oversizedFile = $this->tempDir . '/oversized-deptrac.yaml';
        file_put_contents($oversizedFile, str_repeat('#', 64));

        try {
            $parser->parseFile($oversizedFile, $this->tempDir);
            self::fail('Expected InvalidArgumentException for oversized Deptrac file.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('exceeds maximum allowed size of 32 bytes', $e->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('exceeds maximum allowed size of 32 bytes');
        $parser->parseContent(str_repeat('#', 64), 'deptrac.baseline.yaml');
    }
}
