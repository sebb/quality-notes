<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Debt;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Sebb\QualityNotes\Debt\PsalmBaselineParser;
use Symfony\Component\Process\Process;

final class PsalmBaselineParserTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/quality-notes-psalm-' . bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0777, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tempDir)) {
            (new Process(['rm', '-rf', $this->tempDir]))->run();
        }
    }

    public function testToolSlugIsPsalm(): void
    {
        self::assertSame('psalm', (new PsalmBaselineParser())->toolSlug());
    }

    public function testParsesModernCodeNodesAndNormalizesPaths(): void
    {
        $baselinePath = $this->tempDir . '/build/psalm-baseline.xml';
        mkdir(dirname($baselinePath), 0777, true);

        $absPath = $this->tempDir . '/src/Legacy/Helper.php';
        $xml = <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <files psalm-version="5.26.1@d747f6500b38ac4f7dfc5edbcae6e4b637d7add0">
              <file src="./src/Service/Alpha.php">
                <MixedAssignment>
                  <code><![CDATA[\$value = \$data['key'];]]></code>
                  <code><![CDATA[\$other = \$data['other'];]]></code>
                </MixedAssignment>
                <PossiblyNullReference>
                  <code>\$service-&gt;run()</code>
                </PossiblyNullReference>
              </file>
              <file src="src\\Service\\Alpha.php">
                <UnusedVariable>
                  <code>\$unused</code>
                </UnusedVariable>
              </file>
              <file src="{$absPath}">
                <MixedReturnStatement>
                  <code>return \$x;</code>
                  <code>return \$x;</code>
                </MixedReturnStatement>
              </file>
              <file src="src/EmptyFile.php" />
            </files>
            XML;
        file_put_contents($baselinePath, $xml);

        $summary = (new PsalmBaselineParser())->parseFile($baselinePath, $this->tempDir);

        self::assertSame(6, $summary->total);
        self::assertSame([
            'src/Legacy/Helper.php' => 2,
            'src/Service/Alpha.php' => 4,
        ], $summary->items);
    }

    public function testParsesLegacyOccurrencesAttributeIncludingZeroAndDeduplicatedCodeNodes(): void
    {
        $baselinePath = $this->tempDir . '/psalm-baseline.xml';
        $xml = <<<'XML'
            <?xml version="1.0" encoding="UTF-8"?>
            <files>
              <file src="src/Legacy.php">
                <MixedArgument occurrences="4">
                  <code>$arg</code>
                </MixedArgument>
                <UnusedParam occurrences="2" />
              </file>
              <file src="src/Cleared.php">
                <MixedReturnTypeCoercion occurrences="0" />
              </file>
            </files>
            XML;
        file_put_contents($baselinePath, $xml);

        $summary = (new PsalmBaselineParser())->parseFile($baselinePath, $this->tempDir);

        self::assertSame(6, $summary->total);
        self::assertSame(['src/Legacy.php' => 6], $summary->items);
    }

    public function testStripsUtf8BomAndHandlesEmptyFilesElementAndParseContent(): void
    {
        $bomXml = "\xEF\xBB\xBF<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<files/>\n";
        $emptySummary = (new PsalmBaselineParser())->parseContent($bomXml, 'build/psalm-baseline.xml');
        self::assertSame(0, $emptySummary->total);
        self::assertSame([], $emptySummary->items);

        // Subdirectory baseline path does not get prepended to repo-root-relative src paths
        $content = <<<'XML'
            <?xml version="1.0" encoding="UTF-8"?>
            <files>
              <file src="./src/App.php">
                <MissingReturnType>
                  <code>run</code>
                </MissingReturnType>
              </file>
            </files>
            XML;
        $summary = (new PsalmBaselineParser())->parseContent($content, 'build/psalm/baseline.xml');
        self::assertSame(1, $summary->total);
        self::assertSame(['src/App.php' => 1], $summary->items);
    }

    public function testThrowsWhenBaselineFileDoesNotExistOrIsDirectory(): void
    {
        $parser = new PsalmBaselineParser();

        try {
            $parser->parseFile($this->tempDir . '/missing.xml');
            self::fail('Expected InvalidArgumentException for missing file.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('does not exist or is not readable', $e->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('does not exist or is not readable');
        $parser->parseFile($this->tempDir);
    }

    public function testThrowsOnMalformedXmlOrWrongRootElement(): void
    {
        $parser = new PsalmBaselineParser();

        try {
            $parser->parseContent('<files><file></files>', 'psalm-baseline.xml');
            self::fail('Expected InvalidArgumentException for malformed XML.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('Invalid XML in Psalm baseline', $e->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must have a root <files> element');
        $parser->parseContent('<coverage/>', 'psalm-baseline.xml');
    }

    public function testThrowsOnMissingSrcOrInvalidOccurrences(): void
    {
        $parser = new PsalmBaselineParser();

        try {
            $parser->parseContent('<files><file><MixedAssignment><code>$a</code></MixedAssignment></file></files>', 'psalm-baseline.xml');
            self::fail('Expected InvalidArgumentException for missing src.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('without a valid "src" attribute', $e->getMessage());
        }

        try {
            $parser->parseContent('<files><file src="  "><MixedAssignment><code>$a</code></MixedAssignment></file></files>', 'psalm-baseline.xml');
            self::fail('Expected InvalidArgumentException for blank src.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('without a valid "src" attribute', $e->getMessage());
        }

        try {
            $parser->parseContent('<files><file src="src/A.php"><MixedAssignment occurrences="99999999999999999999"/></file></files>', 'psalm-baseline.xml');
            self::fail('Expected InvalidArgumentException for overflowing occurrences.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('Invalid "occurrences" attribute', $e->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid "occurrences" attribute');
        $parser->parseContent('<files><file src="src/A.php"><MixedAssignment occurrences="-2"/></file></files>', 'psalm-baseline.xml');
    }

    public function testRejectsOversizedBaselineFileAndContent(): void
    {
        $parser = new PsalmBaselineParser(maxFileBytes: 32);

        $oversizedFile = $this->tempDir . '/oversized-psalm.xml';
        file_put_contents($oversizedFile, '<files>' . str_repeat(' ', 64) . '</files>');

        try {
            $parser->parseFile($oversizedFile, $this->tempDir);
            self::fail('Expected InvalidArgumentException for oversized Psalm file.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('exceeds maximum allowed size of 32 bytes', $e->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('exceeds maximum allowed size of 32 bytes');
        $parser->parseContent('<files>' . str_repeat(' ', 64) . '</files>', 'psalm-baseline.xml');
    }
}
