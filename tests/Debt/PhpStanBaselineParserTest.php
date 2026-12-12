<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Debt;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Sebb\QualityNotes\Debt\PhpStanBaselineParser;
use Symfony\Component\Process\Process;

final class PhpStanBaselineParserTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/quality-notes-phpstan-baseline-' . bin2hex(random_bytes(6));
        mkdir($this->tempDir . '/build/phpstan', 0777, true);
        mkdir($this->tempDir . '/src', 0777, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tempDir)) {
            (new Process(['rm', '-rf', $this->tempDir]))->run();
        }
    }

    public function testParsesCommentsMultilineStringsInlineMapsOmittedCountPathsAndGlobalEntries(): void
    {
        $baselinePath = $this->tempDir . '/build/phpstan/baseline.neon';
        file_put_contents($baselinePath, <<<'NEON'
            # Header comment
            parameters:
                ignoreErrors:
                    -
                        message: '''
                            #^Call to an undefined method
                            Foo::bar\(\)\.$#
                        '''
                        count: 2
                        path: ../../src/Alpha.php

                    - { message: '#^Unsafe usage of new static#', path: ../../src/Beta.php } # omitted count => 1

                    -
                        message: '#^Legacy global error$#'
                        count: 3

                    - '#^Bare string global ignore$#'

                    -
                        message: '#^Shared issue$#'
                        paths:
                            - ../../src/Alpha.php
                            - ../../src/Gamma.php

                    -
                        message: '#^Zero count entry$#'
                        count: 0
                        path: ../../src/Zero.php
            NEON);

        $parser = new PhpStanBaselineParser();
        self::assertSame('phpstan', $parser->toolSlug());

        $summary = $parser->parseFile($baselinePath, $this->tempDir);

        // 2 (Alpha) + 1 (Beta) + 3 (global map) + 1 (global string) + 2*1 (paths: Alpha + Gamma) + 0 (Zero) = 9
        self::assertSame(9, $summary->total);
        self::assertSame([
            'src/Alpha.php' => 3,
            'src/Beta.php' => 1,
            'src/Gamma.php' => 1,
        ], $summary->items);
    }

    public function testParsesIncludesAndEmptyBaselines(): void
    {
        $childPath = $this->tempDir . '/build/phpstan/extra.neon';
        file_put_contents($childPath, <<<'NEON'
            parameters:
                ignoreErrors:
                    -
                        message: '#^Child error$#'
                        count: 2
                        path: ../../src/Child.php
            NEON);

        $emptyPath = $this->tempDir . '/build/phpstan/empty.neon';
        file_put_contents($emptyPath, "# Just a comment\n");

        $rootPath = $this->tempDir . '/phpstan-baseline.neon';
        file_put_contents($rootPath, <<<'NEON'
            includes:
                - build/phpstan/extra.neon
                - build/phpstan/empty.neon
            parameters:
                ignoreErrors:
                    -
                        message: '#^Root error$#'
                        path: src/Root.php
            NEON);

        $parser = new PhpStanBaselineParser();
        $summary = $parser->parseFile($rootPath, $this->tempDir);

        self::assertSame(3, $summary->total);
        self::assertSame([
            'src/Child.php' => 2,
            'src/Root.php' => 1,
        ], $summary->items);
    }

    public function testParseContentWithIncludeLoaderMatchesParseFile(): void
    {
        $files = [
            'build/phpstan/baseline.neon' => <<<'NEON'
                includes:
                    - extra.neon
                parameters:
                    ignoreErrors:
                        -
                            message: '#^A$#'
                            count: 2
                            path: ../../src/A.php
                NEON,
            'build/phpstan/extra.neon' => <<<'NEON'
                parameters:
                    ignoreErrors:
                        -
                            message: '#^B$#'
                            path: ../../src/B.php
                NEON,
        ];

        $parser = new PhpStanBaselineParser();
        $summary = $parser->parseContent(
            $files['build/phpstan/baseline.neon'],
            'build/phpstan/baseline.neon',
            static fn (string $rel): ?string => $files[$rel] ?? null,
        );

        self::assertSame(3, $summary->total);
        self::assertSame([
            'src/A.php' => 2,
            'src/B.php' => 1,
        ], $summary->items);
    }

    public function testThrowsOnMissingBaselineFile(): void
    {
        $parser = new PhpStanBaselineParser();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('does not exist or is not readable');

        $parser->parseFile($this->tempDir . '/missing.neon', $this->tempDir);
    }

    public function testThrowsOnCircularIncludes(): void
    {
        $a = $this->tempDir . '/a.neon';
        $b = $this->tempDir . '/b.neon';
        file_put_contents($a, "includes:\n    - b.neon\n");
        file_put_contents($b, "includes:\n    - a.neon\n");

        $parser = new PhpStanBaselineParser();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Circular include detected');

        $parser->parseFile($a, $this->tempDir);
    }

    public function testThrowsOnInvalidNeon(): void
    {
        $bad = $this->tempDir . '/bad.neon';
        file_put_contents($bad, "parameters:\n\tignoreErrors: [\n");

        $parser = new PhpStanBaselineParser();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid NEON');

        $parser->parseFile($bad, $this->tempDir);
    }

    public function testThrowsOnNegativeCountAndMissingContentInclude(): void
    {
        $parser = new PhpStanBaselineParser();

        try {
            $parser->parseContent("parameters:\n    ignoreErrors:\n        - { message: '#a#', count: -1 }\n", 'phpstan-baseline.neon');
            self::fail('Expected InvalidArgumentException for negative count.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('non-negative integer', $e->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('does not exist');

        $parser->parseContent(
            "includes:\n    - missing.neon\n",
            'phpstan-baseline.neon',
            static fn (string $rel): ?string => null,
        );
    }

    public function testThrowsOnMalformedBaselineStructure(): void
    {
        $parser = new PhpStanBaselineParser();

        $invalidPayloads = [
            ['scalar', 'must decode to a NEON map'],
            ["parameters: scalar\n", 'must have a "parameters" map'],
            ["parameters:\n    ignoreErrors: scalar\n", 'must have an "ignoreErrors" list'],
            ["parameters:\n    ignoreErrors:\n        - 123\n", 'Invalid ignoreErrors entry'],
            ["parameters:\n    ignoreErrors:\n        - { message: '#a#', path: '' }\n", 'Invalid ignoreErrors path'],
            ["parameters:\n    ignoreErrors:\n        - { message: '#a#', paths: scalar }\n", 'Invalid ignoreErrors paths list'],
            ["parameters:\n    ignoreErrors:\n        - { message: '#a#', paths: [''] }\n", 'Invalid ignoreErrors paths entry'],
            ["includes: scalar\n", 'must have an "includes" list'],
            ["includes:\n    - ''\n", 'Invalid "includes" entry'],
        ];

        foreach ($invalidPayloads as [$neon, $expectedMessage]) {
            try {
                $parser->parseContent($neon, 'phpstan-baseline.neon');
                self::fail('Expected InvalidArgumentException for: ' . $neon);
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString($expectedMessage, $e->getMessage());
            }
        }

        // Circular include in parseContent
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Circular include detected');
        $parser->parseContent(
            "includes:\n    - b.neon\n",
            'a.neon',
            static fn (string $rel): ?string => match ($rel) {
                'a.neon' => "includes:\n    - b.neon\n",
                'b.neon' => "includes:\n    - a.neon\n",
                default => null,
            },
        );
    }

    public function testParsesWithoutParametersOrIgnoreErrors(): void
    {
        $parser = new PhpStanBaselineParser();

        $emptyContent = $parser->parseContent("# only comment\n", 'phpstan-baseline.neon');
        self::assertSame(0, $emptyContent->total);

        $emptyFile = $this->tempDir . '/empty-root.neon';
        file_put_contents($emptyFile, "# only comment\n");
        self::assertSame(0, $parser->parseFile($emptyFile)->total);

        $noParams = $parser->parseContent("includes: []\n", 'phpstan-baseline.neon');
        self::assertSame(0, $noParams->total);

        $noIgnoreErrors = $parser->parseContent("parameters:\n    level: 8\n", 'phpstan-baseline.neon');
        self::assertSame(0, $noIgnoreErrors->total);

        // Absolute path inside workspaceRoot is stripped to repository-relative path
        $absFile = $this->tempDir . '/abs.neon';
        file_put_contents($absFile, sprintf(
            "parameters:\n    ignoreErrors:\n        - { message: '#a#', path: %s/src/Abs.php }\n",
            $this->tempDir,
        ));
        $absSummary = $parser->parseFile($absFile, $this->tempDir);
        self::assertSame(['src/Abs.php' => 1], $absSummary->items);
    }

    public function testSupportsDiamondIncludesAndBomAndRejectsPathsWithCountOrMissingLoader(): void
    {
        $common = $this->tempDir . '/common.neon';
        $b = $this->tempDir . '/b.neon';
        $c = $this->tempDir . '/c.neon';
        $root = $this->tempDir . '/root.neon';

        file_put_contents($common, "\xEF\xBB\xBFparameters:\n    ignoreErrors:\n        - { message: '#^Common$#', count: 2, path: src/Common.php }\n");
        file_put_contents($b, "includes:\n    - common.neon\nparameters:\n    ignoreErrors:\n        - { message: '#^B$#', path: src/B.php }\n");
        file_put_contents($c, "includes:\n    - common.neon\nparameters:\n    ignoreErrors:\n        - { message: '#^C$#', path: src/C.php }\n");
        file_put_contents($root, "includes:\n    - b.neon\n    - c.neon\n");

        $parser = new PhpStanBaselineParser();

        // Diamond include in parseFile() counts common.neon once (not circular, not double-counted)
        $fileSummary = $parser->parseFile($root, $this->tempDir);
        self::assertSame(4, $fileSummary->total);
        self::assertSame(['src/B.php' => 1, 'src/C.php' => 1, 'src/Common.php' => 2], $fileSummary->items);

        // Diamond include in parseContent() behaves identically (and strips UTF-8 BOM)
        $contentMap = [
            'root.neon' => (string) file_get_contents($root),
            'b.neon' => (string) file_get_contents($b),
            'c.neon' => (string) file_get_contents($c),
            'common.neon' => (string) file_get_contents($common),
        ];
        $contentSummary = $parser->parseContent(
            $contentMap['root.neon'],
            'root.neon',
            static fn (string $rel): ?string => $contentMap[$rel] ?? null,
        );
        self::assertSame(4, $contentSummary->total);
        self::assertSame(['src/B.php' => 1, 'src/C.php' => 1, 'src/Common.php' => 2], $contentSummary->items);

        // parseContent() with includes and no loader fails fast
        try {
            $parser->parseContent("includes:\n    - b.neon\n", 'root.neon');
            self::fail('Expected InvalidArgumentException when includeLoader is null.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('no include loader was provided', $e->getMessage());
        }

        // paths + count is rejected
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('cannot combine "paths" with "count"');
        $parser->parseContent("parameters:\n    ignoreErrors:\n        - { message: '#x#', count: 2, paths: [src/A.php, src/B.php] }\n", 'phpstan-baseline.neon');
    }

    public function testRejectsNeonListPayloadsListParametersAndPathWithPaths(): void
    {
        $parser = new PhpStanBaselineParser();

        $cases = [
            ["- a\n- b\n", 'must decode to a NEON map'],
            ["[a, b]\n", 'must decode to a NEON map'],
            ["0: a\n1: b\n", 'must decode to a NEON map'],
            ["parameters:\n    - a\n    - b\n", 'must have a "parameters" map'],
            ["parameters:\n    ignoreErrors:\n        - { message: '#x#', path: src/A.php, paths: [src/B.php] }\n", 'cannot combine "path" with "paths"'],
            ["parameters:\n    ignoreErrors:\n        - { message: '#x#', path: src/A.php, paths: [] }\n", 'cannot combine "path" with "paths"'],
        ];

        foreach ($cases as [$neon, $expectedMessage]) {
            try {
                $parser->parseContent($neon, 'phpstan-baseline.neon');
                self::fail(sprintf('Expected InvalidArgumentException containing "%s".', $expectedMessage));
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString($expectedMessage, $e->getMessage());
            }
        }
    }

    public function testRejectsFileIncludesEscapingWorkspaceRootViaRelativeAbsoluteOrSymlink(): void
    {
        $outsideDir = sys_get_temp_dir() . '/quality-notes-phpstan-outside-' . bin2hex(random_bytes(6));
        mkdir($outsideDir, 0777, true);
        $outsideFile = $outsideDir . '/secret.neon';
        file_put_contents($outsideFile, "parameters:\n    ignoreErrors:\n        - { message: '#secret#', path: src/Secret.php }\n");

        try {
            $parser = new PhpStanBaselineParser();

            // 1. Escape via ../
            $relativeEscape = $this->tempDir . '/relative-escape.neon';
            $outsideBasename = basename($outsideDir) . '/secret.neon';
            file_put_contents($relativeEscape, "includes:\n    - ../{$outsideBasename}\n");

            try {
                $parser->parseFile($relativeEscape, $this->tempDir);
                self::fail('Expected InvalidArgumentException for ../ include escape.');
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('resolves outside the workspace root', $e->getMessage());
            }

            // 2. Escape via absolute path outside workspace
            $absoluteEscape = $this->tempDir . '/absolute-escape.neon';
            file_put_contents($absoluteEscape, "includes:\n    - {$outsideFile}\n");

            try {
                $parser->parseFile($absoluteEscape, $this->tempDir);
                self::fail('Expected InvalidArgumentException for absolute include escape.');
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('resolves outside the workspace root', $e->getMessage());
            }

            // 3. Escape via symlink inside workspace pointing outside workspace
            $symlinkPath = $this->tempDir . '/build/phpstan/link.neon';
            if (!@symlink($outsideFile, $symlinkPath)) {
                self::markTestSkipped('Symlinks are not supported in this environment.');
            }

            $symlinkEscape = $this->tempDir . '/symlink-escape.neon';
            file_put_contents($symlinkEscape, "includes:\n    - build/phpstan/link.neon\n");

            try {
                $parser->parseFile($symlinkEscape, $this->tempDir);
                self::fail('Expected InvalidArgumentException for symlink file include escape.');
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('resolves outside the workspace root', $e->getMessage());
            }

            // 4. Escape via symlinked directory inside workspace pointing outside workspace
            $symlinkDirPath = $this->tempDir . '/build/phpstan/ext';
            if (!@symlink($outsideDir, $symlinkDirPath)) {
                self::markTestSkipped('Directory symlinks are not supported in this environment.');
            }

            $symlinkDirEscape = $this->tempDir . '/symlink-dir-escape.neon';
            file_put_contents($symlinkDirEscape, "includes:\n    - build/phpstan/ext/secret.neon\n");

            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('resolves outside the workspace root');
            $parser->parseFile($symlinkDirEscape, $this->tempDir);
        } finally {
            if (is_dir($outsideDir)) {
                (new Process(['rm', '-rf', $outsideDir]))->run();
            }
        }
    }

    public function testRejectsContentIncludesEscapingRepositoryRoot(): void
    {
        $parser = new PhpStanBaselineParser();
        $loader = static fn (string $rel): string => "parameters: {}\n";

        foreach (['../outside.neon', '/etc/passwd'] as $escapingInclude) {
            try {
                $parser->parseContent(
                    sprintf("includes:\n    - %s\n", $escapingInclude),
                    'phpstan-baseline.neon',
                    $loader,
                );
                self::fail(sprintf('Expected InvalidArgumentException for escaping include "%s".', $escapingInclude));
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('resolves outside the workspace root', $e->getMessage());
            }
        }
    }

    public function testRejectsOversizedBaselineFileAndContent(): void
    {
        $parser = new PhpStanBaselineParser(maxFileBytes: 32);

        $exactFile = $this->tempDir . '/exact.neon';
        file_put_contents($exactFile, str_repeat('#', 32));
        self::assertSame(0, $parser->parseFile($exactFile, $this->tempDir)->total);
        self::assertSame(0, $parser->parseContent(str_repeat('#', 32), 'phpstan-baseline.neon')->total);

        $oversizedFile = $this->tempDir . '/oversized.neon';
        file_put_contents($oversizedFile, str_repeat('#', 33));

        try {
            $parser->parseFile($oversizedFile, $this->tempDir);
            self::fail('Expected InvalidArgumentException for oversized file.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('exceeds maximum allowed size of 32 bytes', $e->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('exceeds maximum allowed size of 32 bytes');
        $parser->parseContent(str_repeat('#', 33), 'phpstan-baseline.neon');
    }
}
