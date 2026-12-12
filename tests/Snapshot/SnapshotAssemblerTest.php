<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Snapshot;

use InvalidArgumentException;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PHPUnit\Framework\TestCase;
use Sebb\QualityNotes\Analysis\CognitiveComplexityCalculator;
use Sebb\QualityNotes\Analysis\CyclomaticComplexityCalculator;
use Sebb\QualityNotes\Analysis\SourceAnalyzer;
use Sebb\QualityNotes\Analysis\TypeCoverageCalculator;
use Sebb\QualityNotes\Coverage\CloverParser;
use Sebb\QualityNotes\Debt\BaselineDebtCollector;
use Sebb\QualityNotes\Debt\DeptracBaselineParser;
use Sebb\QualityNotes\Debt\PhpStanBaselineParser;
use Sebb\QualityNotes\Debt\PsalmBaselineParser;
use Sebb\QualityNotes\Snapshot\SnapshotAssembler;
use Symfony\Component\Process\Process;

final class SnapshotAssemblerTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/quality-notes-assembler-' . bin2hex(random_bytes(6));
        mkdir($this->tempDir . '/src', 0777, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tempDir)) {
            (new Process(['rm', '-rf', $this->tempDir]))->run();
        }
    }

    private function createAssembler(): SnapshotAssembler
    {
        $nodeFinder = new NodeFinder();

        return new SnapshotAssembler(
            new CloverParser(),
            new SourceAnalyzer(
                new CyclomaticComplexityCalculator(),
                new CognitiveComplexityCalculator(),
                new TypeCoverageCalculator($nodeFinder),
                $nodeFinder,
                (new ParserFactory())->createForNewestSupportedVersion(),
            ),
            new BaselineDebtCollector([
                new PhpStanBaselineParser(),
                new PsalmBaselineParser(),
                new DeptracBaselineParser(),
            ]),
        );
    }

    public function testThrowsWhenNoMetricInputsAreProvided(): void
    {
        $assembler = $this->createAssembler();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('No metric inputs provided.');

        $assembler->collect(null, [], $this->tempDir);
    }

    public function testCollectsCloverOnlySourceOnlyAndCombinedSnapshots(): void
    {
        $sourceFile = $this->tempDir . '/src/Sample.php';
        file_put_contents(
            $sourceFile,
            <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App;

            final class Sample
            {
                public function add(int $a, int $b): int
                {
                    if ($a > 0) {
                        return $a + $b;
                    }

                    return $b;
                }
            }
            PHP,
        );

        $cloverFile = $this->tempDir . '/coverage.xml';
        file_put_contents(
            $cloverFile,
            <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <coverage generated="1700000000">
              <project timestamp="1700000000">
                <file name="{$sourceFile}">
                  <class name="App\\Sample" namespace="App">
                    <metrics complexity="2" methods="1" coveredmethods="1" conditionals="0" coveredconditionals="0" statements="3" coveredstatements="3" elements="4" coveredelements="4"/>
                  </class>
                  <metrics loc="18" ncloc="12" classes="1" methods="1" coveredmethods="1" conditionals="0" coveredconditionals="0" statements="3" coveredstatements="3" elements="4" coveredelements="4"/>
                </file>
                <metrics files="1" loc="18" ncloc="12" classes="1" methods="1" coveredmethods="1" conditionals="0" coveredconditionals="0" statements="3" coveredstatements="3" elements="4" coveredelements="4"/>
              </project>
            </coverage>
            XML,
        );

        $assembler = $this->createAssembler();

        $cloverOnly = $assembler->collect($cloverFile, [], $this->tempDir);
        self::assertNotNull($cloverOnly->coverage);
        self::assertNull($cloverOnly->complexity);
        self::assertNull($cloverOnly->types);
        self::assertSame(100.0, $cloverOnly->coverage->project->percentage);

        $sourceOnly = $assembler->collect(null, ['src'], $this->tempDir);
        self::assertNull($sourceOnly->coverage);
        self::assertNotNull($sourceOnly->complexity);
        self::assertNotNull($sourceOnly->types);
        self::assertSame(1, $sourceOnly->complexity->project->cognitive->max);
        self::assertSame(100.0, $sourceOnly->types->project->percentage);

        $combined = $assembler->collect($cloverFile, ['src'], $this->tempDir);
        self::assertNotNull($combined->coverage);
        self::assertNotNull($combined->complexity);
        self::assertNotNull($combined->types);
    }

    public function testStripsSeparateCloverRootWithoutAffectingWorkspaceForSource(): void
    {
        file_put_contents($this->tempDir . '/src/helpers.php', "<?php\nfunction helper(): int { return 1; }\n");

        $cloverFile = $this->tempDir . '/foreign-coverage.xml';
        file_put_contents(
            $cloverFile,
            <<<'XML'
            <?xml version="1.0" encoding="UTF-8"?>
            <coverage generated="1700000000">
              <project timestamp="1700000000">
                <file name="/app/src/helpers.php">
                  <line num="2" type="method" name="helper" complexity="1" crap="1.0" count="1"/>
                  <metrics statements="1" coveredstatements="1"/>
                </file>
                <metrics statements="1" coveredstatements="1"/>
              </project>
            </coverage>
            XML,
        );

        $snapshot = $this->createAssembler()->collect($cloverFile, ['src'], $this->tempDir, '/app');

        self::assertNotNull($snapshot->coverage);
        self::assertArrayHasKey('src/helpers.php', $snapshot->coverage->items);
        self::assertNotNull($snapshot->complexity);
        self::assertArrayHasKey('src/helpers.php', $snapshot->complexity->items);
        self::assertSame('src/helpers.php', $snapshot->metadata->itemLocations['src/helpers.php']->path ?? null);
    }

    public function testThrowsWhenCloverRootIsNotAbsolute(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must be an absolute path');

        $this->createAssembler()->collect(null, ['src'], $this->tempDir, 'app');
    }

    public function testThrowsWhenCloverRootHasLeadingWhitespace(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must be an absolute path');

        $this->createAssembler()->collect(null, ['src'], $this->tempDir, ' /app');
    }

    public function testCollectsAndCombinesMultiplePhpStanBaselines(): void
    {
        $b1 = $this->tempDir . '/phpstan-baseline.neon';
        $b2 = $this->tempDir . '/phpstan-extra.neon';
        file_put_contents($b1, "parameters:\n    ignoreErrors:\n        - { message: '#a#', count: 2, path: src/A.php }\n");
        file_put_contents($b2, "parameters:\n    ignoreErrors:\n        - { message: '#b#', count: 3, path: src/A.php }\n        - { message: '#c#', path: src/B.php }\n");

        $snapshot = $this->createAssembler()->collect(null, [], $this->tempDir, null, ['phpstan' => [$b1, $b2]]);

        self::assertNotNull($snapshot->debt);
        self::assertSame(6, $snapshot->debt->total);
        self::assertSame([
            'src/A.php' => 5,
            'src/B.php' => 1,
        ], $snapshot->debt->tools['phpstan']->items);
    }

    public function testCollectsAndCombinesPsalmAndPhpStanBaselines(): void
    {
        $phpstan = $this->tempDir . '/phpstan-baseline.neon';
        $psalm1 = $this->tempDir . '/psalm-baseline.xml';
        $psalm2 = $this->tempDir . '/psalm-extra.xml';

        $deptrac = $this->tempDir . '/deptrac.baseline.yaml';

        file_put_contents($phpstan, "parameters:\n    ignoreErrors:\n        - { message: '#a#', count: 2, path: src/A.php }\n");
        file_put_contents($psalm1, "<files><file src=\"src/A.php\"><MixedAssignment><code>\$a</code></MixedAssignment></file></files>\n");
        file_put_contents($psalm2, "<files><file src=\"src/C.php\"><UnusedVariable occurrences=\"3\"/></file></files>\n");
        file_put_contents($deptrac, "deptrac:\n  skip_violations:\n    App\\A:\n      - App\\B\n");

        $snapshot = $this->createAssembler()->collect(null, [], $this->tempDir, null, [
            'phpstan' => [$phpstan],
            'psalm' => [$psalm1, $psalm2],
            'deptrac' => [$deptrac],
        ]);

        self::assertNotNull($snapshot->debt);
        self::assertSame(7, $snapshot->debt->total);
        self::assertSame(['deptrac', 'phpstan', 'psalm'], array_keys($snapshot->debt->tools));
        self::assertSame(['App\\A' => 1], $snapshot->debt->tools['deptrac']->items);
        self::assertSame(['src/A.php' => 2], $snapshot->debt->tools['phpstan']->items);
        self::assertSame(['src/A.php' => 1, 'src/C.php' => 3], $snapshot->debt->tools['psalm']->items);
    }

    public function testCombinesCloverAndPhp84SourceWithPropertyHooksAndAnonymousClass(): void
    {
        $sourceFile = $this->tempDir . '/src/HookedService.php';
        file_put_contents(
            $sourceFile,
            <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Service;

            final class HookedService
            {
                public string $label {
                    get => $this->label;
                    set($value) {
                        $this->label = trim($value);
                    }
                }

                public function makeHelper(): object
                {
                    return new class {
                        public function ping(): int
                        {
                            return 1;
                        }
                    };
                }
            }
            PHP,
        );

        $cloverFile = $this->tempDir . '/coverage.xml';
        file_put_contents(
            $cloverFile,
            <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <coverage generated="1700000000">
              <project timestamp="1700000000">
                <file name="{$sourceFile}">
                  <class name="App\\Service\\HookedService" namespace="App\\Service">
                    <metrics complexity="3" methods="2" coveredmethods="2" conditionals="0" coveredconditionals="0" statements="4" coveredstatements="4" elements="6" coveredelements="6"/>
                  </class>
                  <class name="App\\Service\\HookedService@anonymous/src/HookedService.php:18\$0" namespace="App\\Service">
                    <metrics complexity="1" methods="1" coveredmethods="1" conditionals="0" coveredconditionals="0" statements="1" coveredstatements="1" elements="2" coveredelements="2"/>
                  </class>
                  <metrics loc="25" ncloc="18" classes="2" methods="3" coveredmethods="3" conditionals="0" coveredconditionals="0" statements="5" coveredstatements="5" elements="8" coveredelements="8"/>
                </file>
                <metrics files="1" loc="25" ncloc="18" classes="2" methods="3" coveredmethods="3" conditionals="0" coveredconditionals="0" statements="5" coveredstatements="5" elements="8" coveredelements="8"/>
              </project>
            </coverage>
            XML,
        );

        $snapshot = $this->createAssembler()->collect($cloverFile, ['src'], $this->tempDir);

        self::assertNotNull($snapshot->coverage);
        self::assertNotNull($snapshot->complexity);
        self::assertNotNull($snapshot->types);

        self::assertSame(['App\Service\HookedService'], array_keys($snapshot->coverage->items));
        self::assertSame(['App\Service\HookedService'], array_keys($snapshot->complexity->items));
        self::assertSame(['App\Service\HookedService'], array_keys($snapshot->types->items));
        self::assertSame(100.0, $snapshot->types->project->percentage);
        self::assertSame(7, $snapshot->metadata->itemLocations['App\Service\HookedService']->line ?? null);
    }
}
