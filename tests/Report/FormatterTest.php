<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Report;

use PHPUnit\Framework\TestCase;
use Sebb\QualityNotes\Complexity\ComplexityDistribution;
use Sebb\QualityNotes\Complexity\ComplexityItemMetrics;
use Sebb\QualityNotes\Complexity\ComplexityProjectMetrics;
use Sebb\QualityNotes\Complexity\ComplexitySummary;
use Sebb\QualityNotes\Coverage\CoverageSummary;
use Sebb\QualityNotes\Coverage\ItemMetrics;
use Sebb\QualityNotes\Debt\DebtSummary;
use Sebb\QualityNotes\Debt\ToolDebtSummary;
use Sebb\QualityNotes\Diff\ComplexityDiffer;
use Sebb\QualityNotes\Diff\ComplexityItemDiff;
use Sebb\QualityNotes\Diff\CoverageDiffer;
use Sebb\QualityNotes\Diff\DebtDiffer;
use Sebb\QualityNotes\Diff\ItemChangeType;
use Sebb\QualityNotes\Diff\ItemDiff;
use Sebb\QualityNotes\Diff\QualityDiff;
use Sebb\QualityNotes\Diff\TypeCoverageDiffer;
use Sebb\QualityNotes\Diff\TypeCoverageItemDiff;
use Sebb\QualityNotes\Report\ConsoleFormatter;
use Sebb\QualityNotes\Report\ConsoleStyleHelper;
use Sebb\QualityNotes\Report\JsonFormatter;
use Sebb\QualityNotes\Report\MarkdownCoverageOnlyFormatter;
use Sebb\QualityNotes\Report\MarkdownFormatter;
use Sebb\QualityNotes\Report\MarkdownPrimitives;
use Sebb\QualityNotes\Report\MarkdownSummaryFormatter;
use Sebb\QualityNotes\Report\MarkdownUnifiedCellFormatter;
use Sebb\QualityNotes\Report\MarkdownUnifiedTableFormatter;
use Sebb\QualityNotes\Report\ReportItemSorter;
use Sebb\QualityNotes\Report\SortTier;
use Sebb\QualityNotes\Report\UnifiedItemRow;
use Sebb\QualityNotes\Report\UnifiedItemTableBuilder;
use Sebb\QualityNotes\Serializer\QualitySerializer;
use Sebb\QualityNotes\Snapshot\ItemLocation;
use Sebb\QualityNotes\Snapshot\SourceMetadata;
use Sebb\QualityNotes\Types\TypeBucket;
use Sebb\QualityNotes\Types\TypeCoverageMetrics;
use Sebb\QualityNotes\Types\TypeCoverageSummary;
use Symfony\Component\Console\Output\BufferedOutput;

final class FormatterTest extends TestCase
{
    public function testFormattersHandleMissingBaseline(): void
    {
        $current = new CoverageSummary(
            project: new ItemMetrics(statements: 50, covered: 40),
        );

        $diff = new QualityDiff(coverage: (new CoverageDiffer())->diff($current));

        $consoleOutput = new BufferedOutput();
        $this->createConsoleFormatter()->render($diff, $consoleOutput);
        self::assertStringContainsString('Test Coverage: 80.00% (40/50 statements) — no baseline note found', $consoleOutput->fetch());

        $markdown = $this->createMarkdownFormatter()->format($diff);
        self::assertStringContainsString('### 📊 Test Coverage: 80.00%', $markdown);
        self::assertStringContainsString('40/50 statements · *No baseline coverage note found*', $markdown);

        $json = (new JsonFormatter(QualitySerializer::createDefault()))->format($diff);
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertIsArray($decoded['coverage']);
        self::assertNull($decoded['coverage']['baseline']);
        self::assertNull($decoded['coverage']['project_percentage_delta']);
    }

    public function testFormattersHandleNoChangedItems(): void
    {
        $summary = new CoverageSummary(
            project: new ItemMetrics(statements: 50, covered: 40),
            items: [
                'App\Service\StableService' => new ItemMetrics(statements: 50, covered: 40),
            ],
        );

        $diff = new QualityDiff(coverage: (new CoverageDiffer())->diff($summary, $summary, 'abc1234def5678'));

        $consoleOutput = new BufferedOutput();
        $this->createConsoleFormatter()->render($diff, $consoleOutput);
        $consoleText = $consoleOutput->fetch();
        self::assertStringContainsString('Test Coverage: 80.00% (unchanged vs abc1234 | 40/50 statements)', $consoleText);
        self::assertStringNotContainsString('➔', $consoleText);
        self::assertDoesNotMatchRegularExpression('/(?<!\d)0\.00%/', $consoleText);
        self::assertStringContainsString('No item-level coverage changes.', $consoleText);

        $markdown = $this->createMarkdownFormatter()->format($diff);
        self::assertStringContainsString('### ⚪ Test Coverage: 80.00%', $markdown);
        self::assertStringContainsString('No coverage changes vs `abc1234` · 40/50 statements', $markdown);
        self::assertStringNotContainsString('➔', $markdown);
        self::assertDoesNotMatchRegularExpression('/(?<!\d)0\.00%/', $markdown);
        self::assertStringNotContainsString('| Class / File |', $markdown);
    }

    public function testFormattersRenderAddedModifiedAndRemovedItems(): void
    {
        $baseline = new CoverageSummary(
            project: new ItemMetrics(statements: 100, covered: 85),
            items: [
                'App\Service\DroppedService' => new ItemMetrics(statements: 50, covered: 45),
                'App\Service\ImprovedService' => new ItemMetrics(statements: 30, covered: 20),
                'App\Service\RemovedService' => new ItemMetrics(statements: 20, covered: 20),
            ],
        );

        $current = new CoverageSummary(
            project: new ItemMetrics(statements: 100, covered: 80),
            items: [
                'App\Service\AddedService' => new ItemMetrics(statements: 20, covered: 18),
                'App\Service\DroppedService' => new ItemMetrics(statements: 50, covered: 35),
                'App\Service\ImprovedService' => new ItemMetrics(statements: 30, covered: 27),
            ],
        );

        $diff = new QualityDiff(coverage: (new CoverageDiffer())->diff($current, $baseline, 'fedcba987654', commitsBehindTarget: 2));

        $consoleOutput = new BufferedOutput();
        $this->createConsoleFormatter()->render($diff, $consoleOutput);
        $consoleText = $consoleOutput->fetch();

        self::assertStringContainsString('85.00% ➔ 80.00% (-5.00% vs fedcba9 (2 commits behind target) | 80/100 statements)', $consoleText);
        self::assertStringContainsString('NEW', $consoleText);
        self::assertStringContainsString('CHANGED', $consoleText);
        self::assertStringContainsString('REMOVED', $consoleText);
        self::assertStringContainsString('App\Service\AddedService', $consoleText);
        self::assertStringContainsString('App\Service\DroppedService', $consoleText);
        self::assertStringContainsString('was 20/20', $consoleText);

        $markdown = $this->createMarkdownFormatter()->format($diff);
        self::assertStringContainsString('### 🔴 Test Coverage: 80.00% (-5.00%)', $markdown);
        self::assertStringContainsString('Down from 85.00% vs `fedcba9` *(2 commits behind target)* · 80/100 statements', $markdown);
        self::assertStringContainsString('| `App\Service\DroppedService` | 70.00% | 🔴 **-20.00%** | 35/50 |', $markdown);
        self::assertStringContainsString('| `App\Service\AddedService` | 90.00% | 🆕 New | 18/20 |', $markdown);
        self::assertStringContainsString('| `App\Service\ImprovedService` | 90.00% | 🟢 **+23.33%** | 27/30 |', $markdown);
        self::assertStringContainsString('| ~~`App\Service\RemovedService`~~ | ~~100.00%~~ | 🗑️ Removed | ~~20/20~~ |', $markdown);

        $json = (new JsonFormatter(QualitySerializer::createDefault()))->format($diff);
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertIsArray($decoded['coverage']);
        self::assertSame('fedcba987654', $decoded['coverage']['baseline_commit']);
        self::assertSame(2, $decoded['coverage']['commits_behind_target']);
        self::assertSame(-5.0, $decoded['coverage']['project_percentage_delta']);
        self::assertIsArray($decoded['coverage']['changed_items']);
        self::assertCount(4, $decoded['coverage']['changed_items']);
    }

    public function testMarkdownFormatterHandlesUnchangedOverallWithItemChangesAndSortsRows(): void
    {
        $baseline = new CoverageSummary(
            project: new ItemMetrics(statements: 150, covered: 120),
            items: [
                'App\Service\BigDropService' => new ItemMetrics(statements: 50, covered: 45),
                'App\Service\SmallDropService' => new ItemMetrics(statements: 20, covered: 18),
                'App\Service\SmallGainService' => new ItemMetrics(statements: 20, covered: 10),
                'App\Service\BigGainService' => new ItemMetrics(statements: 20, covered: 10),
                'App\Service\FlatService' => new ItemMetrics(statements: 10, covered: 10),
                'App\Service\RemovedService' => new ItemMetrics(statements: 30, covered: 27),
            ],
        );

        $current = new CoverageSummary(
            project: new ItemMetrics(statements: 155, covered: 124),
            items: [
                'App\Service\BigDropService' => new ItemMetrics(statements: 50, covered: 39),
                'App\Service\SmallDropService' => new ItemMetrics(statements: 20, covered: 17),
                'App\Service\AddedService' => new ItemMetrics(statements: 30, covered: 24),
                'App\Service\BigGainService' => new ItemMetrics(statements: 20, covered: 18),
                'App\Service\SmallGainService' => new ItemMetrics(statements: 20, covered: 11),
                'App\Service\FlatService' => new ItemMetrics(statements: 15, covered: 15),
            ],
        );

        $diff = new QualityDiff(coverage: (new CoverageDiffer())->diff($current, $baseline, 'b6c5271abcdef'));
        $markdown = $this->createMarkdownFormatter()->format($diff);

        self::assertStringContainsString('### ⚪ Test Coverage: 80.00%', $markdown);
        self::assertStringContainsString('Unchanged vs `b6c5271` · 124/155 statements', $markdown);
        self::assertStringNotContainsString('➔', $markdown);
        self::assertDoesNotMatchRegularExpression('/(?<!\d)0\.00%/', $markdown);

        $expectedRows = [
            '| `App\Service\BigDropService` | 78.00% | 🔴 **-12.00%** | 39/50 |',
            '| `App\Service\SmallDropService` | 85.00% | 🔴 **-5.00%** | 17/20 |',
            '| `App\Service\AddedService` | 80.00% | 🆕 New | 24/30 |',
            '| `App\Service\BigGainService` | 90.00% | 🟢 **+40.00%** | 18/20 |',
            '| `App\Service\SmallGainService` | 55.00% | 🟢 **+5.00%** | 11/20 |',
            '| `App\Service\FlatService` | 100.00% | ⚪ Unchanged | 10/10 → 15/15 |',
            '| ~~`App\Service\RemovedService`~~ | ~~90.00%~~ | 🗑️ Removed | ~~27/30~~ |',
        ];

        $previousPos = -1;
        foreach ($expectedRows as $row) {
            $pos = strpos($markdown, $row);
            self::assertNotFalse($pos, sprintf('Expected row not found: %s', $row));
            self::assertGreaterThan($previousPos, $pos);
            $previousPos = $pos;
        }
    }

    public function testMarkdownFormatterEscapesPipesInItemNames(): void
    {
        $baseline = new CoverageSummary(
            project: new ItemMetrics(statements: 10, covered: 8),
            items: [
                'src/old|file.php' => new ItemMetrics(statements: 10, covered: 8),
            ],
        );

        $current = new CoverageSummary(
            project: new ItemMetrics(statements: 20, covered: 18),
            items: [
                'src/foo|bar.php' => new ItemMetrics(statements: 20, covered: 18),
            ],
        );

        $diff = new QualityDiff(coverage: (new CoverageDiffer())->diff($current, $baseline, 'abcdef123456'));
        $markdown = $this->createMarkdownFormatter()->format($diff);

        self::assertStringContainsString('| `src/foo\|bar.php` | 90.00% | 🆕 New | 18/20 |', $markdown);
        self::assertStringContainsString('| ~~`src/old\|file.php`~~ | ~~80.00%~~ | 🗑️ Removed | ~~8/10~~ |', $markdown);
    }

    public function testFormattersRenderMultiMetricScorecardAndPerSectionChanges(): void
    {
        $coverageBase = new CoverageSummary(
            project: new ItemMetrics(statements: 100, covered: 80, maxCrap: 22.0, crapHotspots: 0),
            items: [
                'App\Service\OrderService' => new ItemMetrics(statements: 50, covered: 35),
            ],
        );
        $coverageCurr = new CoverageSummary(
            project: new ItemMetrics(statements: 100, covered: 86, maxCrap: 14.0, crapHotspots: 0),
            items: [
                'App\Service\OrderService' => new ItemMetrics(statements: 50, covered: 41),
            ],
        );

        $complexityBase = new ComplexitySummary(
            project: new ComplexityProjectMetrics(
                files: 2,
                classes: 2,
                methods: 6,
                ncloc: 120,
                cyclomatic: new ComplexityDistribution(total: 18, avg: 3.0, max: 8),
                cognitive: new ComplexityDistribution(total: 15, avg: 2.5, max: 10, hotspots: 0),
            ),
            items: [
                'App\Service\OrderService' => new ComplexityItemMetrics(
                    methods: 4,
                    ncloc: 80,
                    cyclomatic: new ComplexityDistribution(total: 12, avg: 3.0, max: 8),
                    cognitive: new ComplexityDistribution(total: 10, avg: 2.5, max: 10, hotspots: 0),
                ),
            ],
        );

        $complexityCurr = new ComplexitySummary(
            project: new ComplexityProjectMetrics(
                files: 2,
                classes: 2,
                methods: 6,
                ncloc: 115,
                cyclomatic: new ComplexityDistribution(total: 14, avg: 2.33, max: 6),
                cognitive: new ComplexityDistribution(total: 11, avg: 1.83, max: 6, hotspots: 0),
            ),
            items: [
                'App\Service\OrderService' => new ComplexityItemMetrics(
                    methods: 4,
                    ncloc: 75,
                    cyclomatic: new ComplexityDistribution(total: 8, avg: 2.0, max: 6),
                    cognitive: new ComplexityDistribution(total: 6, avg: 1.5, max: 6, hotspots: 0),
                ),
            ],
        );

        $typesBase = new TypeCoverageSummary(
            project: new TypeCoverageMetrics(
                typed: 18,
                total: 20,
                params: new TypeBucket(8, 10),
                returns: new TypeBucket(6, 6),
                properties: new TypeBucket(4, 4),
                constants: new TypeBucket(0, 0),
            ),
            items: [
                'App\Service\OrderService' => new TypeBucket(18, 20),
            ],
        );

        $typesCurr = new TypeCoverageSummary(
            project: new TypeCoverageMetrics(
                typed: 20,
                total: 20,
                params: new TypeBucket(10, 10),
                returns: new TypeBucket(6, 6),
                properties: new TypeBucket(4, 4),
                constants: new TypeBucket(0, 0),
            ),
            items: [
                'App\Service\OrderService' => new TypeBucket(20, 20),
            ],
        );

        $qualityDiff = new QualityDiff(
            coverage: (new CoverageDiffer())->diff($coverageCurr, $coverageBase, '1234567abcdef'),
            complexity: (new ComplexityDiffer())->diff($complexityCurr, $complexityBase, '1234567abcdef'),
            types: (new TypeCoverageDiffer())->diff($typesCurr, $typesBase, '1234567abcdef'),
        );

        $markdown = $this->createMarkdownFormatter()->format($qualityDiff);
        self::assertStringContainsString('### 📊 Quality Summary', $markdown);
        self::assertStringContainsString('Compared against `1234567`', $markdown);
        self::assertStringContainsString('| 🛡️ Test Coverage | 80.00% | 86.00% (86/100) | 🟢 **+6.00%** |', $markdown);
        self::assertStringContainsString('| 💩 Max CRAP | 22.00 | 14.00 | 🟢 **-8.00** |', $markdown);
        self::assertStringContainsString('| 🧠 Cognitive Complexity | max 10 · avg 2.50 | max 6 · avg 1.83 | 🟢 **max -4 · avg -0.67** |', $markdown);
        self::assertStringContainsString('| 🕸️ Cyclomatic Complexity | max 8 · avg 3.00 | max 6 · avg 2.33 | 🟢 **max -2 · avg -0.67** |', $markdown);
        self::assertStringContainsString('| 🧩 Type Coverage | 90.00% | 100.00% (20/20) | 🟢 **+10.00%** |', $markdown);
        self::assertStringContainsString("<details>\n<summary><strong>Changed Classes / Files</strong> (1)</summary>\n\n| Class / File | 🛡️ Coverage | 🧠 Complexity (max) | 🧩 Types |", $markdown);
        self::assertStringContainsString('| `App\Service\OrderService` | 82.00% 🟢 **+12.00%** (41/50) | 🟢 cog 6 (**-4**, tot 6, **-4**) · cyc 6 (**-2**, tot 8, **-4**) | 100.00% 🟢 **+10.00%** (20/20) |', $markdown);
        self::assertStringNotContainsString('Test Coverage Changes', $markdown);
        self::assertStringNotContainsString('Complexity Changes', $markdown);
        self::assertStringNotContainsString('Type Coverage Changes', $markdown);

        $consoleOutput = new BufferedOutput();
        $this->createConsoleFormatter()->render($qualityDiff, $consoleOutput);
        $consoleText = $consoleOutput->fetch();
        self::assertStringContainsString('Test Coverage: 80.00% ➔ 86.00%', $consoleText);
        self::assertStringContainsString('Max CRAP 14.00', $consoleText);
        self::assertStringContainsString('Cognitive Complexity: max 10 ➔ 6', $consoleText);
        self::assertStringContainsString('Cyclomatic Complexity: max 8 ➔ 6', $consoleText);
        self::assertStringContainsString('Type Coverage: 90.00% ➔ 100.00%', $consoleText);
    }

    public function testFormattersHandleCoverageOnlyCrapAndMultiMetricWithoutBaseline(): void
    {
        $covBase = new CoverageSummary(
            project: new ItemMetrics(statements: 100, covered: 90, maxCrap: 20.0, crapHotspots: 0),
        );
        $covCurr = new CoverageSummary(
            project: new ItemMetrics(statements: 100, covered: 85, maxCrap: 42.5, crapHotspots: 2),
        );

        $coverageOnlyDiff = new QualityDiff(
            coverage: (new CoverageDiffer())->diff($covCurr, $covBase, 'abc1234'),
        );
        $coverageOnlyMd = $this->createMarkdownFormatter()->format($coverageOnlyDiff);
        self::assertStringContainsString('Max CRAP 42.50 (+22.50), 2 > 30', $coverageOnlyMd);

        $flatCrapMd = $this->createMarkdownFormatter()->format(new QualityDiff(
            coverage: (new CoverageDiffer())->diff($covBase, $covBase, 'abc1234'),
        ));
        self::assertStringContainsString('90/100 statements · Max CRAP 20.00', $flatCrapMd);

        $multiNoBaseDiff = new QualityDiff(
            coverage: (new CoverageDiffer())->diff($covCurr),
            complexity: (new ComplexityDiffer())->diff(new ComplexitySummary(
                project: new ComplexityProjectMetrics(
                    files: 1,
                    classes: 1,
                    methods: 2,
                    ncloc: 40,
                    cyclomatic: new ComplexityDistribution(total: 6, avg: 3.0, max: 4),
                    cognitive: new ComplexityDistribution(total: 18, avg: 9.0, max: 16, hotspots: 1),
                ),
            )),
            types: (new TypeCoverageDiffer())->diff(new TypeCoverageSummary(
                project: new TypeCoverageMetrics(
                    typed: 9,
                    total: 10,
                    params: new TypeBucket(4, 5),
                    returns: new TypeBucket(3, 3),
                    properties: new TypeBucket(2, 2),
                    constants: new TypeBucket(0, 0),
                ),
            )),
        );

        $markdown = $this->createMarkdownFormatter()->format($multiNoBaseDiff);
        self::assertStringContainsString('*No baseline quality note found*', $markdown);
        self::assertStringContainsString('| 🛡️ Test Coverage | — | 85.00% (85/100) | 🆕 No baseline |', $markdown);
        self::assertStringContainsString('| 💩 Max CRAP | — | 42.50 (2 > 30) | — |', $markdown);
        self::assertStringContainsString('| 🧠 Cognitive Complexity | — | max 16 · avg 9.00 (1 > 15) | 🆕 No baseline |', $markdown);
        self::assertStringContainsString('| 🕸️ Cyclomatic Complexity | — | max 4 · avg 3.00 | 🆕 No baseline |', $markdown);
        self::assertStringContainsString('| 🧩 Type Coverage | — | 90.00% (9/10) | 🆕 No baseline |', $markdown);

        $consoleOutput = new BufferedOutput();
        $this->createConsoleFormatter()->render($multiNoBaseDiff, $consoleOutput);
        $consoleText = $consoleOutput->fetch();
        self::assertStringContainsString('Complexity: Cognitive max 16 (avg 9.00, 1 hotspots), Cyclomatic max 4 (avg 3.00) — no baseline note found', $consoleText);
        self::assertStringContainsString('Type Coverage: 90.00% (9/10 declarations) — no baseline note found', $consoleText);
    }

    public function testFormattersHandleMultiMetricRegressionsUnchangedAndAllItemRowVariants(): void
    {
        $covBase = new CoverageSummary(
            project: new ItemMetrics(statements: 100, covered: 90, maxCrap: 25.0, crapHotspots: 0),
        );
        $covCurr = new CoverageSummary(
            project: new ItemMetrics(statements: 100, covered: 84, maxCrap: 40.0, crapHotspots: 1),
        );

        $complexityBase = new ComplexitySummary(
            project: new ComplexityProjectMetrics(
                files: 5,
                classes: 5,
                methods: 10,
                ncloc: 200,
                cyclomatic: new ComplexityDistribution(total: 30, avg: 3.0, max: 10),
                cognitive: new ComplexityDistribution(total: 40, avg: 4.0, max: 18, hotspots: 1),
            ),
            items: [
                'App\WorseMax' => new ComplexityItemMetrics(2, 30, new ComplexityDistribution(4, 2.0, 3), new ComplexityDistribution(6, 3.0, 4, 0)),
                'App\WorseTotalOnly' => new ComplexityItemMetrics(3, 40, new ComplexityDistribution(6, 2.0, 3), new ComplexityDistribution(6, 2.0, 4, 0)),
                'App\Better' => new ComplexityItemMetrics(2, 30, new ComplexityDistribution(10, 5.0, 8), new ComplexityDistribution(14, 7.0, 12, 0)),
                'App\ZeroDelta' => new ComplexityItemMetrics(1, 20, new ComplexityDistribution(2, 2.0, 2), new ComplexityDistribution(2, 2.0, 2, 0)),
                'App\RemovedComplexity' => new ComplexityItemMetrics(2, 25, new ComplexityDistribution(5, 2.5, 4), new ComplexityDistribution(5, 2.5, 4, 0)),
            ],
        );
        $complexityCurr = new ComplexitySummary(
            project: new ComplexityProjectMetrics(
                files: 5,
                classes: 5,
                methods: 11,
                ncloc: 220,
                cyclomatic: new ComplexityDistribution(total: 32, avg: 2.91, max: 12),
                cognitive: new ComplexityDistribution(total: 52, avg: 4.73, max: 20, hotspots: 2),
            ),
            items: [
                'App\AddedComplexity' => new ComplexityItemMetrics(1, 15, new ComplexityDistribution(3, 3.0, 3), new ComplexityDistribution(5, 5.0, 5, 0)),
                'App\WorseMax' => new ComplexityItemMetrics(2, 35, new ComplexityDistribution(8, 4.0, 6), new ComplexityDistribution(12, 6.0, 9, 0)),
                'App\WorseTotalOnly' => new ComplexityItemMetrics(4, 50, new ComplexityDistribution(8, 2.0, 3), new ComplexityDistribution(10, 2.5, 4, 0)),
                'App\Better' => new ComplexityItemMetrics(2, 25, new ComplexityDistribution(4, 2.0, 3), new ComplexityDistribution(6, 3.0, 5, 0)),
                'App\ZeroDelta' => new ComplexityItemMetrics(2, 30, new ComplexityDistribution(2, 1.0, 2), new ComplexityDistribution(2, 1.0, 2, 0)),
            ],
        );

        $typesBase = new TypeCoverageSummary(
            project: new TypeCoverageMetrics(
                typed: 18,
                total: 20,
                params: new TypeBucket(8, 10),
                returns: new TypeBucket(6, 6),
                properties: new TypeBucket(4, 4),
                constants: new TypeBucket(0, 0),
            ),
            items: [
                'App\TypeWorse' => new TypeBucket(9, 10),
                'App\TypeBetter' => new TypeBucket(5, 10),
                'App\TypeFlatPct' => new TypeBucket(1, 2),
                'App\TypeRemoved' => new TypeBucket(3, 4),
            ],
        );
        $typesCurr = new TypeCoverageSummary(
            project: new TypeCoverageMetrics(
                typed: 16,
                total: 20,
                params: new TypeBucket(6, 10),
                returns: new TypeBucket(6, 6),
                properties: new TypeBucket(4, 4),
                constants: new TypeBucket(0, 0),
            ),
            items: [
                'App\TypeAdded' => new TypeBucket(4, 4),
                'App\TypeWorse' => new TypeBucket(7, 10),
                'App\TypeBetter' => new TypeBucket(8, 10),
                'App\TypeFlatPct' => new TypeBucket(2, 4),
            ],
        );

        $diff = new QualityDiff(
            coverage: (new CoverageDiffer())->diff($covCurr, $covBase, 'fedcba987654', commitsBehindTarget: 3),
            complexity: (new ComplexityDiffer())->diff($complexityCurr, $complexityBase, 'fedcba987654', commitsBehindTarget: 3),
            types: (new TypeCoverageDiffer())->diff($typesCurr, $typesBase, 'fedcba987654', commitsBehindTarget: 3),
        );

        $markdown = $this->createMarkdownFormatter()->format($diff);
        self::assertStringContainsString('Compared against `fedcba9` *(3 commits behind target)*', $markdown);
        self::assertStringContainsString('| 🛡️ Test Coverage | 90.00% | 84.00% (84/100) | 🔴 **-6.00%** |', $markdown);
        self::assertStringContainsString('| 💩 Max CRAP | 25.00 | 40.00 (1 > 30) | 🔴 **+15.00** |', $markdown);
        self::assertStringContainsString('| 🧠 Cognitive Complexity | max 18 · avg 4.00 (1 > 15) | max 20 · avg 4.73 (2 > 15) | 🔴 **max +2 · avg +0.73 · hotspots +1** |', $markdown);
        self::assertStringContainsString('| 🕸️ Cyclomatic Complexity | max 10 · avg 3.00 | max 12 · avg 2.91 | 🔴 **max +2 · avg -0.09** |', $markdown);
        self::assertStringContainsString('| 🧩 Type Coverage | 90.00% | 80.00% (16/20) | 🔴 **-10.00%** |', $markdown);

        self::assertStringContainsString('| `App\WorseMax` | — | 🔴 cog 9 (**+5**, tot 12, **+6**) · cyc 6 (**+3**, tot 8, **+4**) | — |', $markdown);
        self::assertStringContainsString('| `App\WorseTotalOnly` | — | cog 4 (tot 10, **+4**) · cyc 3 (tot 8, **+2**) | — |', $markdown);
        self::assertStringContainsString('| 🆕 `App\AddedComplexity` | — | cog 5 (tot 5) · cyc 3 (tot 3) | — |', $markdown);
        self::assertStringContainsString('| `App\Better` | — | 🟢 cog 5 (**-7**, tot 6, **-8**) · cyc 3 (**-5**, tot 4, **-6**) | — |', $markdown);
        self::assertStringContainsString('| `App\ZeroDelta` | — | cog 2 (tot 2) · cyc 2 (tot 2) | — |', $markdown);
        self::assertStringContainsString('| 🗑️ ~~`App\RemovedComplexity`~~ | — | ~~cog 4 (tot 5) · cyc 4 (tot 5)~~ | — |', $markdown);

        self::assertStringContainsString('| `App\TypeWorse` | — | — | 70.00% 🔴 **-20.00%** (7/10) |', $markdown);
        self::assertStringContainsString('| 🆕 `App\TypeAdded` | — | — | 100.00% (4/4) |', $markdown);
        self::assertStringContainsString('| `App\TypeBetter` | — | — | 80.00% 🟢 **+30.00%** (8/10) |', $markdown);
        self::assertStringContainsString('| `App\TypeFlatPct` | — | — | 50.00% (1/2 → 2/4) |', $markdown);
        self::assertStringContainsString('| 🗑️ ~~`App\TypeRemoved`~~ | — | — | ~~75.00% (3/4)~~ |', $markdown);

        $consoleOutput = new BufferedOutput();
        $this->createConsoleFormatter()->render($diff, $consoleOutput);
        $consoleText = $consoleOutput->fetch();
        self::assertStringContainsString('App\RemovedComplexity', $consoleText);
        self::assertStringContainsString('was 4/5', $consoleText);
        self::assertStringContainsString('tot +4', $consoleText);
        self::assertStringContainsString('App\ZeroDelta', $consoleText);
        self::assertStringContainsString('UNCHANGED', $consoleText);
        self::assertStringContainsString('App\TypeRemoved', $consoleText);
        self::assertStringContainsString('was 3/4', $consoleText);
        self::assertStringContainsString('1/2 → 2/4', $consoleText);

        // Also cover unchanged project summary rows + empty changedItems on ConsoleFormatter
        $unchangedDiff = new QualityDiff(
            coverage: (new CoverageDiffer())->diff($covBase, $covBase, 'fedcba987654'),
            complexity: (new ComplexityDiffer())->diff($complexityBase, $complexityBase, 'fedcba987654'),
            types: (new TypeCoverageDiffer())->diff($typesBase, $typesBase, 'fedcba987654'),
        );
        $unchangedMarkdown = $this->createMarkdownFormatter()->format($unchangedDiff);
        self::assertStringContainsString('| 🛡️ Test Coverage | 90.00% | 90.00% (90/100) | ⚪ Unchanged |', $unchangedMarkdown);
        self::assertStringContainsString('| 💩 Max CRAP | 25.00 | 25.00 | ⚪ Unchanged |', $unchangedMarkdown);
        self::assertStringContainsString('| 🧠 Cognitive Complexity | max 18 · avg 4.00 (1 > 15) | max 18 · avg 4.00 (1 > 15) | ⚪ Unchanged |', $unchangedMarkdown);
        self::assertStringContainsString('| 🕸️ Cyclomatic Complexity | max 10 · avg 3.00 | max 10 · avg 3.00 | ⚪ Unchanged |', $unchangedMarkdown);
        self::assertStringContainsString('| 🧩 Type Coverage | 90.00% | 90.00% (18/20) | ⚪ Unchanged |', $unchangedMarkdown);

        $unchangedConsole = new BufferedOutput();
        $this->createConsoleFormatter()->render($unchangedDiff, $unchangedConsole);
        $unchangedConsoleText = $unchangedConsole->fetch();
        self::assertStringContainsString('Test Coverage: 90.00% (unchanged vs fedcba9 | 90/100 statements | Max CRAP 25.00)', $unchangedConsoleText);
        self::assertStringContainsString('Cognitive Complexity: max 18 (unchanged vs fedcba9 | avg 4.00, 1 hotspots)', $unchangedConsoleText);
        self::assertStringContainsString('Cyclomatic Complexity: max 10 (unchanged | avg 3.00, 10 methods)', $unchangedConsoleText);
        self::assertStringContainsString('Type Coverage: 90.00% (unchanged vs fedcba9 | 18/20 declarations)', $unchangedConsoleText);
        self::assertStringNotContainsString('➔', $unchangedConsoleText);
        self::assertStringContainsString('No item-level complexity changes.', $unchangedConsoleText);
        self::assertStringContainsString('No item-level type coverage changes.', $unchangedConsoleText);
    }

    public function testConsoleFormatterHandlesUnchangedOverallWithItemChanges(): void
    {
        $baseline = new CoverageSummary(
            project: new ItemMetrics(statements: 50, covered: 40),
            items: [
                'App\Service\FlatService' => new ItemMetrics(statements: 10, covered: 10),
                'App\Service\DropService' => new ItemMetrics(statements: 40, covered: 30),
            ],
        );

        $current = new CoverageSummary(
            project: new ItemMetrics(statements: 55, covered: 44),
            items: [
                'App\Service\FlatService' => new ItemMetrics(statements: 15, covered: 15),
                'App\Service\DropService' => new ItemMetrics(statements: 40, covered: 29),
            ],
        );

        $diff = new QualityDiff(coverage: (new CoverageDiffer())->diff($current, $baseline, 'b6c5271abcdef'));

        $consoleOutput = new BufferedOutput();
        $this->createConsoleFormatter()->render($diff, $consoleOutput);
        $consoleText = $consoleOutput->fetch();

        self::assertStringContainsString('Test Coverage: 80.00% (unchanged vs b6c5271 | 44/55 statements)', $consoleText);
        self::assertStringNotContainsString('➔', $consoleText);
        self::assertStringContainsString('UNCHANGED', $consoleText);
        self::assertStringContainsString('unchanged', $consoleText);
        self::assertStringContainsString('10/10 → 15/15', $consoleText);
    }

    public function testFormattersHighlightNewlyAddedFilesWithLowCoverage(): void
    {
        $baseline = new CoverageSummary(
            project: new ItemMetrics(statements: 50, covered: 45),
            items: [
                'App\Service\DropService' => new ItemMetrics(statements: 30, covered: 27),
                'App\Service\GainService' => new ItemMetrics(statements: 10, covered: 8),
                'App\Service\FlatService' => new ItemMetrics(statements: 5, covered: 5),
                'App\Service\RemovedService' => new ItemMetrics(statements: 5, covered: 5),
            ],
        );

        $current = new CoverageSummary(
            project: new ItemMetrics(statements: 100, covered: 65),
            items: [
                'App\Service\DropService' => new ItemMetrics(statements: 30, covered: 24),
                'App\Service\GainService' => new ItemMetrics(statements: 10, covered: 10),
                'App\Service\FlatService' => new ItemMetrics(statements: 10, covered: 10),
                'App\Service\ZeroNewService' => new ItemMetrics(statements: 10, covered: 0),
                'App\Service\LowNewService' => new ItemMetrics(statements: 10, covered: 5),
                'App\Service\MetThresholdService' => new ItemMetrics(statements: 10, covered: 8),
                'App\Service\HighNewService' => new ItemMetrics(statements: 20, covered: 18),
                'App\Service\EmptyNewService' => new ItemMetrics(statements: 0, covered: 0),
            ],
        );

        $diff = new QualityDiff(coverage: (new CoverageDiffer())->diff($current, $baseline, 'abcdef123456'));

        // Default threshold (0.0): only 0%-covered non-empty new file is flagged
        $defaultMarkdown = $this->createMarkdownFormatter()->format($diff);
        self::assertStringContainsString('| `App\Service\ZeroNewService` | 0.00% | ⚠️ **New (low coverage)** | 0/10 |', $defaultMarkdown);
        self::assertStringContainsString('| `App\Service\LowNewService` | 50.00% | 🆕 New | 5/10 |', $defaultMarkdown);
        self::assertStringContainsString('| `App\Service\EmptyNewService` | 100.00% | 🆕 New | 0/0 |', $defaultMarkdown);

        $defaultConsole = new BufferedOutput();
        $this->createConsoleFormatter()->render($diff, $defaultConsole);
        $defaultConsoleText = $defaultConsole->fetch();
        self::assertStringContainsString('NEW (LOW)', $defaultConsoleText);
        self::assertMatchesRegularExpression('/NEW \(LOW\).*App\\\\Service\\\\ZeroNewService.*low/s', $defaultConsoleText);

        // Custom threshold (80.0): flags 0% and 50%, leaves 80% and 90% as normal New, sorts low-coverage new first
        $customMarkdown = $this->createMarkdownFormatter()->format($diff, newFileCoverageThreshold: 80.0);
        $expectedOrder = [
            '| `App\Service\DropService` | 80.00% | 🔴 **-10.00%** | 24/30 |',
            '| `App\Service\ZeroNewService` | 0.00% | ⚠️ **New (low coverage)** | 0/10 |',
            '| `App\Service\LowNewService` | 50.00% | ⚠️ **New (low coverage)** | 5/10 |',
            '| `App\Service\EmptyNewService` | 100.00% | 🆕 New | 0/0 |',
            '| `App\Service\HighNewService` | 90.00% | 🆕 New | 18/20 |',
            '| `App\Service\MetThresholdService` | 80.00% | 🆕 New | 8/10 |',
            '| `App\Service\GainService` | 100.00% | 🟢 **+20.00%** | 10/10 |',
            '| `App\Service\FlatService` | 100.00% | ⚪ Unchanged | 5/5 → 10/10 |',
            '| ~~`App\Service\RemovedService`~~ | ~~100.00%~~ | 🗑️ Removed | ~~5/5~~ |',
        ];

        $previousPos = -1;
        foreach ($expectedOrder as $row) {
            $pos = strpos($customMarkdown, $row);
            self::assertNotFalse($pos, sprintf('Expected row not found: %s', $row));
            self::assertGreaterThan($previousPos, $pos);
            $previousPos = $pos;
        }

        $customConsole = new BufferedOutput();
        $this->createConsoleFormatter()->render($diff, $customConsole, newFileCoverageThreshold: 80.0);
        $customConsoleText = $customConsole->fetch();
        self::assertMatchesRegularExpression('/NEW \(LOW\).*App\\\\Service\\\\LowNewService/s', $customConsoleText);
        self::assertMatchesRegularExpression('/\|\s*NEW\s*\|\s*App\\\\Service\\\\MetThresholdService/', $customConsoleText);

        $expectedConsoleOrder = [
            'App\Service\DropService',
            'App\Service\ZeroNewService',
            'App\Service\LowNewService',
            'App\Service\EmptyNewService',
            'App\Service\HighNewService',
            'App\Service\MetThresholdService',
            'App\Service\GainService',
            'App\Service\FlatService',
            'App\Service\RemovedService',
        ];
        $previousConsolePos = -1;
        foreach ($expectedConsoleOrder as $itemName) {
            $pos = strpos($customConsoleText, $itemName);
            self::assertNotFalse($pos, sprintf('Expected item not found in console output: %s', $itemName));
            self::assertGreaterThan($previousConsolePos, $pos);
            $previousConsolePos = $pos;
        }
    }

    public function testConsoleFormatterReportsFlatMaxComplexityChangesAndCyclomaticItemDelta(): void
    {
        $baseline = new ComplexitySummary(
            project: new ComplexityProjectMetrics(
                files: 2,
                classes: 2,
                methods: 4,
                ncloc: 80,
                cyclomatic: new ComplexityDistribution(total: 12, avg: 3.0, max: 8),
                cognitive: new ComplexityDistribution(total: 40, avg: 10.0, max: 10, hotspots: 0),
            ),
            items: [
                'App\CycOnlyWorse' => new ComplexityItemMetrics(2, 30, new ComplexityDistribution(4, 2.0, 3), new ComplexityDistribution(4, 2.0, 2, 0)),
            ],
        );

        $worseAvg = new ComplexitySummary(
            project: new ComplexityProjectMetrics(
                files: 2,
                classes: 2,
                methods: 4,
                ncloc: 90,
                cyclomatic: new ComplexityDistribution(total: 14, avg: 3.5, max: 8),
                cognitive: new ComplexityDistribution(total: 60, avg: 15.0, max: 10, hotspots: 1),
            ),
            items: [
                'App\CycOnlyWorse' => new ComplexityItemMetrics(2, 30, new ComplexityDistribution(6, 3.0, 5), new ComplexityDistribution(4, 2.0, 2, 0)),
            ],
        );

        $worseDiff = new QualityDiff(complexity: (new ComplexityDiffer())->diff($worseAvg, $baseline, 'abcdef123456'));
        $worseOut = new BufferedOutput();
        $this->createConsoleFormatter()->render($worseDiff, $worseOut);
        $worseText = $worseOut->fetch();

        self::assertStringNotContainsString('unchanged', $worseText);
        self::assertStringContainsString('Cognitive Complexity: max 10 (avg +5.00, hotspots +1 vs abcdef1 | avg 15.00, 1 hotspots)', $worseText);
        self::assertStringContainsString('Cyclomatic Complexity: max 8 (avg +0.50 | avg 3.50, 4 methods)', $worseText);
        self::assertStringContainsString('cyc +2', $worseText);

        $betterAvg = new ComplexitySummary(
            project: new ComplexityProjectMetrics(
                files: 2,
                classes: 2,
                methods: 4,
                ncloc: 75,
                cyclomatic: new ComplexityDistribution(total: 10, avg: 2.5, max: 8),
                cognitive: new ComplexityDistribution(total: 38, avg: 9.5, max: 10, hotspots: 0),
            ),
        );

        $betterDiff = new QualityDiff(complexity: (new ComplexityDiffer())->diff($betterAvg, $baseline, 'abcdef123456'));
        $betterOut = new BufferedOutput();
        $this->createConsoleFormatter()->render($betterDiff, $betterOut);
        $betterText = $betterOut->fetch();

        self::assertStringNotContainsString('unchanged', $betterText);
        self::assertStringContainsString('Cognitive Complexity: max 10 (avg -0.50 vs abcdef1 | avg 9.50, 0 hotspots)', $betterText);
        self::assertStringContainsString('Cyclomatic Complexity: max 8 (avg -0.50 | avg 2.50, 4 methods)', $betterText);
    }

    public function testFormattersPreserveDivergingPerSectionBaselinesAndWalkBackCounts(): void
    {
        $covBase = new CoverageSummary(new ItemMetrics(100, 80));
        $covCurr = new CoverageSummary(new ItemMetrics(100, 85));

        $compSummary = new ComplexitySummary(new ComplexityProjectMetrics(
            files: 1,
            classes: 1,
            methods: 2,
            ncloc: 20,
            cyclomatic: new ComplexityDistribution(4, 2.0, 3),
            cognitive: new ComplexityDistribution(4, 2.0, 3, 0),
        ));
        $typesSummary = new TypeCoverageSummary(new TypeCoverageMetrics(
            typed: 4,
            total: 4,
            params: new TypeBucket(2, 2),
            returns: new TypeBucket(2, 2),
            properties: new TypeBucket(0, 0),
            constants: new TypeBucket(0, 0),
        ));

        $diff = new QualityDiff(
            coverage: (new CoverageDiffer())->diff($covCurr, $covBase, 'aaa1111000000', commitsBehindTarget: 2),
            complexity: (new ComplexityDiffer())->diff($compSummary, $compSummary, 'bbb2222000000', commitsBehindTarget: 0),
            types: (new TypeCoverageDiffer())->diff($typesSummary, $typesSummary, 'bbb2222000000', commitsBehindTarget: 0),
        );

        $consoleOutput = new BufferedOutput();
        $this->createConsoleFormatter()->render($diff, $consoleOutput);
        $consoleText = $consoleOutput->fetch();
        self::assertStringContainsString('vs aaa1111 (2 commits behind target)', $consoleText);
        self::assertStringContainsString('vs bbb2222 | avg 2.00', $consoleText);
        self::assertStringContainsString('vs bbb2222 | 4/4 declarations', $consoleText);

        $markdown = $this->createMarkdownFormatter()->format($diff);
        self::assertStringContainsString(
            'Compared against Test Coverage: `aaa1111` *(2 commits behind target)* · Complexity, Types: `bbb2222`',
            $markdown,
        );
    }

    public function testUnifiedTableJoinsPartialChangesDynamicColumnsAndSortsRegressionsFirst(): void
    {
        $covBase = new CoverageSummary(
            project: new ItemMetrics(statements: 200, covered: 150, maxCrap: 35.0, crapHotspots: 1),
            items: [
                'App\MultiRegress' => new ItemMetrics(20, 18, maxCrap: 10.0, crapHotspots: 0),
                'App\CovDrop' => new ItemMetrics(20, 18, maxCrap: 8.0, crapHotspots: 0),
                'App\CogWorse' => new ItemMetrics(10, 8, maxCrap: 6.0, crapHotspots: 0),
                'App\CrapWorse' => new ItemMetrics(20, 16, maxCrap: 12.0, crapHotspots: 0),
                'App\CovFlatCount' => new ItemMetrics(10, 10, maxCrap: 5.0, crapHotspots: 0),
                'App\GainAll' => new ItemMetrics(20, 10, maxCrap: 25.0, crapHotspots: 0),
                'App\PartialNewCompTypes' => new ItemMetrics(10, 9, maxCrap: 5.0, crapHotspots: 0),
                'App\PartialRemoved' => new ItemMetrics(10, 10, maxCrap: 3.0, crapHotspots: 0),
                'App\PartialRemovedCompTypes' => new ItemMetrics(10, 10, maxCrap: 4.0, crapHotspots: 0),
                'App\RemovedAll' => new ItemMetrics(10, 10, maxCrap: 4.0, crapHotspots: 0),
            ],
        );
        $covCurr = new CoverageSummary(
            project: new ItemMetrics(statements: 220, covered: 160, maxCrap: 40.0, crapHotspots: 1),
            items: [
                'App\MultiRegress' => new ItemMetrics(20, 14, maxCrap: 18.0, crapHotspots: 0),
                'App\CovDrop' => new ItemMetrics(20, 16, maxCrap: 8.0, crapHotspots: 0),
                'App\CogWorse' => new ItemMetrics(10, 8, maxCrap: 6.0, crapHotspots: 0),
                'App\CrapWorse' => new ItemMetrics(20, 16, maxCrap: 22.0, crapHotspots: 0),
                'App\CovFlatCount' => new ItemMetrics(20, 20, maxCrap: 5.0, crapHotspots: 0),
                'App\GainAll' => new ItemMetrics(20, 16, maxCrap: 15.0, crapHotspots: 0),
                'App\NewLowCov' => new ItemMetrics(10, 2, maxCrap: 12.0, crapHotspots: 0),
                'App\PartialNewCovLow' => new ItemMetrics(10, 1, maxCrap: 20.0, crapHotspots: 0),
                'App\NewHighCog' => new ItemMetrics(10, 10, maxCrap: 42.0, crapHotspots: 1),
                'App\PartialNewCompTypes' => new ItemMetrics(10, 9, maxCrap: 5.0, crapHotspots: 0),
                'App\PartialRemovedCompTypes' => new ItemMetrics(10, 10, maxCrap: 4.0, crapHotspots: 0),
            ],
        );

        $compBase = new ComplexitySummary(
            project: new ComplexityProjectMetrics(5, 5, 10, 100, new ComplexityDistribution(20, 2.0, 6), new ComplexityDistribution(24, 2.4, 8, 0)),
            items: [
                'App\MultiRegress' => new ComplexityItemMetrics(2, 20, new ComplexityDistribution(4, 2.0, 3), new ComplexityDistribution(4, 2.0, 3, 0)),
                'App\CovDrop' => new ComplexityItemMetrics(2, 20, new ComplexityDistribution(4, 2.0, 2), new ComplexityDistribution(4, 2.0, 2, 0)),
                'App\CogWorse' => new ComplexityItemMetrics(2, 20, new ComplexityDistribution(4, 2.0, 2), new ComplexityDistribution(4, 2.0, 3, 0)),
                'App\CogMaxBetterTotalHigher' => new ComplexityItemMetrics(2, 20, new ComplexityDistribution(6, 3.0, 5), new ComplexityDistribution(10, 5.0, 8, 0)),
                'App\GainAll' => new ComplexityItemMetrics(2, 20, new ComplexityDistribution(6, 3.0, 4), new ComplexityDistribution(8, 4.0, 6, 0)),
                'App\PartialNewCovLow' => new ComplexityItemMetrics(1, 10, new ComplexityDistribution(2, 2.0, 2), new ComplexityDistribution(2, 2.0, 2, 0)),
                'App\PartialRemoved' => new ComplexityItemMetrics(1, 10, new ComplexityDistribution(2, 2.0, 2), new ComplexityDistribution(2, 2.0, 2, 0)),
                'App\PartialRemovedCompTypes' => new ComplexityItemMetrics(1, 10, new ComplexityDistribution(2, 2.0, 2), new ComplexityDistribution(2, 2.0, 2, 0)),
                'App\RemovedAll' => new ComplexityItemMetrics(1, 10, new ComplexityDistribution(2, 2.0, 2), new ComplexityDistribution(2, 2.0, 2, 0)),
            ],
        );
        $compCurr = new ComplexitySummary(
            project: new ComplexityProjectMetrics(6, 6, 12, 120, new ComplexityDistribution(24, 2.0, 7), new ComplexityDistribution(28, 2.3, 9, 0)),
            items: [
                'App\MultiRegress' => new ComplexityItemMetrics(2, 25, new ComplexityDistribution(6, 3.0, 5), new ComplexityDistribution(8, 4.0, 7, 0)),
                'App\CovDrop' => new ComplexityItemMetrics(2, 20, new ComplexityDistribution(4, 2.0, 2), new ComplexityDistribution(4, 2.0, 2, 0)),
                'App\CogWorse' => new ComplexityItemMetrics(2, 25, new ComplexityDistribution(5, 2.5, 3), new ComplexityDistribution(8, 4.0, 6, 0)),
                'App\CogMaxBetterTotalHigher' => new ComplexityItemMetrics(3, 30, new ComplexityDistribution(6, 2.0, 5), new ComplexityDistribution(12, 4.0, 5, 0)),
                'App\GainAll' => new ComplexityItemMetrics(2, 18, new ComplexityDistribution(4, 2.0, 3), new ComplexityDistribution(5, 2.5, 4, 0)),
                'App\NewHighCog' => new ComplexityItemMetrics(2, 20, new ComplexityDistribution(6, 3.0, 4), new ComplexityDistribution(12, 6.0, 9, 0)),
                'App\PartialNewCovLow' => new ComplexityItemMetrics(1, 10, new ComplexityDistribution(2, 2.0, 2), new ComplexityDistribution(2, 2.0, 2, 0)),
                'App\PartialNewCompTypes' => new ComplexityItemMetrics(1, 10, new ComplexityDistribution(2, 2.0, 2), new ComplexityDistribution(3, 3.0, 3, 0)),
                'App\PartialRemoved' => new ComplexityItemMetrics(1, 10, new ComplexityDistribution(2, 2.0, 2), new ComplexityDistribution(2, 2.0, 2, 0)),
            ],
        );

        $typesBase = new TypeCoverageSummary(
            project: new TypeCoverageMetrics(18, 20, new TypeBucket(8, 10), new TypeBucket(6, 6), new TypeBucket(4, 4), new TypeBucket(0, 0)),
            items: [
                'App\CovDrop' => new TypeBucket(4, 4),
                'App\TypeDrop' => new TypeBucket(5, 5),
                'App\GainAll' => new TypeBucket(4, 5),
                'App\PartialRemoved' => new TypeBucket(2, 2),
                'App\PartialRemovedCompTypes' => new TypeBucket(2, 2),
                'App\RemovedAll' => new TypeBucket(2, 2),
            ],
        );
        $typesCurr = new TypeCoverageSummary(
            project: new TypeCoverageMetrics(18, 20, new TypeBucket(8, 10), new TypeBucket(6, 6), new TypeBucket(4, 4), new TypeBucket(0, 0)),
            items: [
                'App\CovDrop' => new TypeBucket(4, 4),
                'App\TypeDrop' => new TypeBucket(3, 5),
                'App\GainAll' => new TypeBucket(5, 5),
                'App\PartialRemoved' => new TypeBucket(2, 2),
                'App\NewTypeOnly' => new TypeBucket(3, 3),
                'App\PartialNewCompTypes' => new TypeBucket(4, 4),
            ],
        );

        $diff = new QualityDiff(
            coverage: (new CoverageDiffer())->diff($covCurr, $covBase, 'abc1234'),
            complexity: (new ComplexityDiffer())->diff($compCurr, $compBase, 'abc1234'),
            types: (new TypeCoverageDiffer())->diff($typesCurr, $typesBase, 'abc1234'),
        );

        $markdown = $this->createMarkdownFormatter()->format($diff, newFileCoverageThreshold: 50.0);

        self::assertStringContainsString("<details>\n<summary><strong>Changed Classes / Files</strong> (16)</summary>\n\n| Class / File | 🛡️ Coverage | 💩 CRAP | 🧠 Complexity (max) | 🧩 Types |\n| :--- | :--- | :--- | :--- | :--- |\n", $markdown);

        $expectedOrder = [
            '| `App\MultiRegress` | 70.00% 🔴 **-20.00%** (14/20) | 18.00 🔴 **+8.00** | 🔴 cog 7 (**+4**, tot 8, **+4**) · cyc 5 (**+2**, tot 6, **+2**) | — |',
            '| `App\CovDrop` | 80.00% 🔴 **-10.00%** (16/20) | 8.00 | cog 2 (tot 4) · cyc 2 (tot 4) | 100.00% (4/4) |',
            '| `App\TypeDrop` | — | — | — | 60.00% 🔴 **-40.00%** (3/5) |',
            '| `App\CogWorse` | 80.00% (8/10) | 6.00 | 🔴 cog 6 (**+3**, tot 8, **+4**) · cyc 3 (**+1**, tot 5, **+1**) | — |',
            '| `App\CrapWorse` | 80.00% (16/20) | 22.00 🔴 **+10.00** | — | — |',
            '| `App\PartialNewCovLow` | 10.00% ⚠️ **New (low)** (1/10) | 20.00 🆕 | cog 2 (tot 2) · cyc 2 (tot 2) | — |',
            '| 🆕 `App\NewLowCov` | 20.00% ⚠️ **Low** (2/10) | 12.00 | — | — |',
            '| 🆕 `App\NewHighCog` | 100.00% (10/10) | 42.00 (1 > 30) | cog 9 (tot 12) · cyc 4 (tot 6) | — |',
            '| `App\PartialNewCompTypes` | 90.00% (9/10) | 5.00 | cog 3 (tot 3) · cyc 2 (tot 2) 🆕 | 100.00% 🆕 (4/4) |',
            '| 🆕 `App\NewTypeOnly` | — | — | — | 100.00% (3/3) |',
            '| `App\GainAll` | 80.00% 🟢 **+30.00%** (16/20) | 15.00 🟢 **-10.00** | 🟢 cog 4 (**-2**, tot 5, **-3**) · cyc 3 (**-1**, tot 4, **-2**) | 100.00% 🟢 **+20.00%** (5/5) |',
            '| `App\CogMaxBetterTotalHigher` | — | — | 🟢 cog 5 (**-3**, tot 12, **+2**) · cyc 5 (tot 6) | — |',
            '| `App\CovFlatCount` | 100.00% (10/10 → 20/20) | 5.00 | — | — |',
            '| `App\PartialRemoved` | ~~100.00%~~ 🗑️ (~~10/10~~) | ~~3.00~~ 🗑️ | cog 2 (tot 2) · cyc 2 (tot 2) | 100.00% (2/2) |',
            '| `App\PartialRemovedCompTypes` | 100.00% (10/10) | 4.00 | ~~cog 2 (tot 2) · cyc 2 (tot 2)~~ 🗑️ | ~~100.00%~~ 🗑️ (~~2/2~~) |',
            '| 🗑️ ~~`App\RemovedAll`~~ | ~~100.00% (10/10)~~ | ~~4.00~~ | ~~cog 2 (tot 2) · cyc 2 (tot 2)~~ | ~~100.00% (2/2)~~ |',
        ];

        $previousPos = -1;
        foreach ($expectedOrder as $row) {
            $pos = strpos($markdown, $row);
            self::assertNotFalse($pos, sprintf('Expected unified row not found: %s', $row));
            self::assertGreaterThan($previousPos, $pos, sprintf('Row out of order: %s', $row));
            $previousPos = $pos;
        }

        // Dynamic columns: source-only (--source without --clover) omits Coverage and CRAP
        $sourceOnlyDiff = new QualityDiff(
            complexity: (new ComplexityDiffer())->diff($compCurr, $compBase, 'abc1234'),
            types: (new TypeCoverageDiffer())->diff($typesCurr, $typesBase, 'abc1234'),
        );
        $sourceOnlyMd = $this->createMarkdownFormatter()->format($sourceOnlyDiff);
        self::assertStringContainsString('| Class / File | 🧠 Complexity (max) | 🧩 Types |', $sourceOnlyMd);
        self::assertStringNotContainsString('| 🛡️ Coverage |', $sourceOnlyMd);
        self::assertStringNotContainsString('| 💩 CRAP |', $sourceOnlyMd);

        // Dynamic columns: coverage without CRAP omits CRAP column
        $noCrapCovBase = new CoverageSummary(new ItemMetrics(10, 8), ['App\A' => new ItemMetrics(10, 8)]);
        $noCrapCovCurr = new CoverageSummary(new ItemMetrics(10, 9), ['App\A' => new ItemMetrics(10, 9)]);
        $noCrapDiff = new QualityDiff(
            coverage: (new CoverageDiffer())->diff($noCrapCovCurr, $noCrapCovBase, 'abc1234'),
            types: (new TypeCoverageDiffer())->diff($typesCurr, $typesBase, 'abc1234'),
        );
        $noCrapMd = $this->createMarkdownFormatter()->format($noCrapDiff);
        self::assertStringContainsString('| Class / File | 🛡️ Coverage | 🧩 Types |', $noCrapMd);
        self::assertStringNotContainsString('| 💩 CRAP |', $noCrapMd);
    }

    public function testUnifiedTableWholeDocumentExactOutputPipeEscapingAndMixedAddedRow(): void
    {
        $covBase = new CoverageSummary(
            project: new ItemMetrics(100, 80, maxCrap: 12.0, crapHotspots: 0),
            items: [
                'src/foo|bar.php' => new ItemMetrics(10, 8, maxCrap: 10.0, crapHotspots: 0),
            ],
        );
        $covCurr = new CoverageSummary(
            project: new ItemMetrics(100, 90, maxCrap: 8.0, crapHotspots: 0),
            items: [
                'src/foo|bar.php' => new ItemMetrics(10, 9, maxCrap: 6.0, crapHotspots: 0),
            ],
        );

        $compBase = new ComplexitySummary(
            project: new ComplexityProjectMetrics(1, 1, 2, 20, new ComplexityDistribution(6, 3.0, 4), new ComplexityDistribution(6, 3.0, 5, 0)),
            items: [
                'src/foo|bar.php' => new ComplexityItemMetrics(2, 20, new ComplexityDistribution(6, 3.0, 4), new ComplexityDistribution(6, 3.0, 5, 0)),
            ],
        );
        $compCurr = new ComplexitySummary(
            project: new ComplexityProjectMetrics(1, 1, 2, 20, new ComplexityDistribution(6, 3.0, 3), new ComplexityDistribution(6, 3.0, 3, 0)),
            items: [
                'src/foo|bar.php' => new ComplexityItemMetrics(2, 20, new ComplexityDistribution(6, 3.0, 3), new ComplexityDistribution(6, 3.0, 3, 0)),
            ],
        );

        $typesBase = new TypeCoverageSummary(
            project: new TypeCoverageMetrics(8, 10, new TypeBucket(4, 5), new TypeBucket(4, 5), new TypeBucket(0, 0), new TypeBucket(0, 0)),
            items: [
                'src/foo|bar.php' => new TypeBucket(8, 10),
            ],
        );
        $typesCurr = new TypeCoverageSummary(
            project: new TypeCoverageMetrics(9, 10, new TypeBucket(5, 5), new TypeBucket(4, 5), new TypeBucket(0, 0), new TypeBucket(0, 0)),
            items: [
                'src/foo|bar.php' => new TypeBucket(9, 10),
            ],
        );

        $diff = new QualityDiff(
            coverage: (new CoverageDiffer())->diff($covCurr, $covBase, 'abc1234'),
            complexity: (new ComplexityDiffer())->diff($compCurr, $compBase, 'abc1234'),
            types: (new TypeCoverageDiffer())->diff($typesCurr, $typesBase, 'abc1234'),
        );

        $expected = <<<'MD'
### 📊 Quality Summary

Compared against `abc1234`

| Metric | Baseline | Current | Change |
| :--- | ---: | ---: | :--- |
| 🛡️ Test Coverage | 80.00% | 90.00% (90/100) | 🟢 **+10.00%** |
| 💩 Max CRAP | 12.00 | 8.00 | 🟢 **-4.00** |
| 🧠 Cognitive Complexity | max 5 · avg 3.00 | max 3 · avg 3.00 | 🟢 **max -2** |
| 🕸️ Cyclomatic Complexity | max 4 · avg 3.00 | max 3 · avg 3.00 | 🟢 **max -1** |
| 🧩 Type Coverage | 80.00% | 90.00% (9/10) | 🟢 **+10.00%** |

<details>
<summary><strong>Changed Classes / Files</strong> (1)</summary>

| Class / File | 🛡️ Coverage | 💩 CRAP | 🧠 Complexity (max) | 🧩 Types |
| :--- | :--- | :--- | :--- | :--- |
| `src/foo\|bar.php` | 90.00% 🟢 **+10.00%** (9/10) | 6.00 🟢 **-4.00** | 🟢 cog 3 (**-2**, tot 6) · cyc 3 (**-1**, tot 6) | 90.00% 🟢 **+10.00%** (9/10) |

</details>

MD;

        self::assertSame($expected, $this->createMarkdownFormatter()->format($diff));

        // Unit check: added in coverage, modified in complexity => not added everywhere
        $mixedRow = new UnifiedItemRow(
            name: 'App\MixedAdded',
            coverageDiff: new ItemDiff('App\MixedAdded', ItemChangeType::Added, null, new ItemMetrics(10, 10)),
            currentCoverage: new ItemMetrics(10, 10),
            complexityDiff: new ComplexityItemDiff(
                'App\MixedAdded',
                ItemChangeType::Modified,
                $compBase->items['src/foo|bar.php'],
                $compCurr->items['src/foo|bar.php'],
            ),
            currentComplexity: $compCurr->items['src/foo|bar.php'],
        );
        self::assertTrue($mixedRow->isAdded());
        self::assertFalse($mixedRow->isAddedEverywhere());
    }

    public function testFormatsMixedTypeCountsAndDeltasInConsoleAndMarkdown(): void
    {
        // 1. No baseline with mixed > 0
        $noBase = new QualityDiff(
            types: (new TypeCoverageDiffer())->diff(
                $this->createMixedTypeSummary(10, 10, 2, ['App\A' => new TypeBucket(10, 10, mixed: 2)]),
            ),
        );
        $consoleNoBase = new BufferedOutput();
        $this->createConsoleFormatter()->render($noBase, $consoleNoBase);
        self::assertStringContainsString('10/10 declarations | 2 mixed', $consoleNoBase->fetch());

        $mdNoBase = $this->createMarkdownFormatter()->format($noBase);
        self::assertStringContainsString('| 🧩 Type Coverage | — | 100.00% (10/10, 2 mixed) | 🆕 No baseline |', $mdNoBase);

        // 2. Mixed decrease at unchanged percentage + mixed increase + zero mixed
        $base = $this->createMixedTypeSummary(20, 20, 3, [
            'App\Narrowed' => new TypeBucket(10, 10, mixed: 3),
            'App\Regressed' => new TypeBucket(10, 10, mixed: 0),
        ]);
        $curr = $this->createMixedTypeSummary(20, 20, 4, [
            'App\Narrowed' => new TypeBucket(10, 10, mixed: 1),
            'App\Regressed' => new TypeBucket(10, 10, mixed: 3),
        ]);
        $diff = new QualityDiff(
            types: (new TypeCoverageDiffer())->diff($curr, $base, 'abc1234'),
        );

        $consoleOut = new BufferedOutput();
        $this->createConsoleFormatter()->render($diff, $consoleOut);
        $consoleText = $consoleOut->fetch();
        self::assertStringContainsString('20/20 declarations | 4 mixed (+1)', $consoleText);
        self::assertStringContainsString('mixed -2', $consoleText);
        self::assertStringContainsString('mixed +3', $consoleText);
        self::assertStringContainsString('(3→1 mixed)', $consoleText);
        self::assertStringContainsString('(0→3 mixed)', $consoleText);

        $md = $this->createMarkdownFormatter()->format($diff);
        self::assertStringContainsString('| 🧩 Type Coverage | 100.00% (3 mixed) | 100.00% (20/20, 4 mixed) | 🔴 **mixed +1** |', $md);
        // Regressed item (mixed +3) sorts before improved item (mixed -2)
        $posRegressed = strpos($md, '`App\Regressed`');
        $posNarrowed = strpos($md, '`App\Narrowed`');
        self::assertNotFalse($posRegressed);
        self::assertNotFalse($posNarrowed);
        self::assertLessThan($posNarrowed, $posRegressed);
        self::assertStringContainsString('100.00% 🔴 **mixed +3** (10/10, 0→3 mixed)', $md);
        self::assertStringContainsString('100.00% 🟢 **mixed -2** (10/10, 3→1 mixed)', $md);

        // 3. Simultaneous percentage change + mixedDelta + Added/Removed items with mixed > 0
        $baseCombo = $this->createMixedTypeSummary(10, 12, 2, [
            'App\Combo' => new TypeBucket(4, 6, mixed: 1),
            'App\RemovedMixed' => new TypeBucket(6, 6, mixed: 1),
        ]);
        $currCombo = $this->createMixedTypeSummary(11, 12, 4, [
            'App\Combo' => new TypeBucket(5, 6, mixed: 2),
            'App\AddedMixed' => new TypeBucket(6, 6, mixed: 2),
        ]);
        $comboDiff = new QualityDiff(
            types: (new TypeCoverageDiffer())->diff($currCombo, $baseCombo, 'abc1234'),
        );
        $comboMd = $this->createMarkdownFormatter()->format($comboDiff);
        self::assertStringContainsString('| 🧩 Type Coverage | 83.33% (2 mixed) | 91.67% (11/12, 4 mixed) | 🟢 **+8.34%** · mixed **+2** |', $comboMd);
        self::assertStringContainsString('83.33% 🟢 **+16.66%** · **mixed +1** (5/6, 1→2 mixed)', $comboMd);
        self::assertStringContainsString('| 🆕 `App\AddedMixed` | 100.00% (6/6, 2 mixed) |', $comboMd);
        self::assertStringContainsString('~~100.00% (6/6, 1 mixed)~~', $comboMd);
    }

    /**
     * @param array<string, TypeBucket> $items
     */
    private function createMixedTypeSummary(int $typed, int $total, ?int $mixed, array $items): TypeCoverageSummary
    {
        return new TypeCoverageSummary(
            project: new TypeCoverageMetrics(
                typed: $typed,
                total: $total,
                params: new TypeBucket($typed, $total, mixed: $mixed),
                returns: new TypeBucket(0, 0, mixed: $mixed !== null ? 0 : null),
                properties: new TypeBucket(0, 0, mixed: $mixed !== null ? 0 : null),
                constants: new TypeBucket(0, 0, mixed: $mixed !== null ? 0 : null),
                mixed: $mixed,
            ),
            items: $items,
        );
    }

    private function createMarkdownFormatter(): MarkdownFormatter
    {
        $primitives = new MarkdownPrimitives();

        return new MarkdownFormatter(
            new MarkdownCoverageOnlyFormatter($primitives, new ReportItemSorter()),
            new MarkdownSummaryFormatter($primitives),
            new MarkdownUnifiedTableFormatter(
                new UnifiedItemTableBuilder(),
                new MarkdownUnifiedCellFormatter($primitives),
                $primitives,
            ),
        );
    }

    private function createConsoleFormatter(): ConsoleFormatter
    {
        return new ConsoleFormatter(new ConsoleStyleHelper(), new ReportItemSorter());
    }

    public function testFormatsDebtInConsoleMarkdownJsonAndUnifiedTable(): void
    {
        $baseDebt = new DebtSummary(tools: [
            'phpstan' => new ToolDebtSummary(total: 12, items: [
                'App\\Deleted' => 2,
                'src/Alpha.php' => 2,
                'src/Beta.php' => 2,
                'src/Cleared.php' => 3,
                'src/Multi.php' => 3,
            ]),
        ]);
        $currDebt = new DebtSummary(tools: [
            'phpstan' => new ToolDebtSummary(total: 13, items: [
                'src/Alpha.php' => 4,
                'src/Beta.php' => 2,
                'src/Multi.php' => 2,
                'src/NewDebt.php' => 3,
                'src/Procedural.php' => 2,
            ]),
        ]);

        $debtDiff = (new DebtDiffer())->diff($currDebt, $baseDebt, 'abc1234');
        $coverageDiff = (new CoverageDiffer())->diff(
            new CoverageSummary(new ItemMetrics(30, 24), [
                'App\\Alpha' => new ItemMetrics(10, 8),
                'App\\Beta' => new ItemMetrics(10, 9),
                'App\\MultiOne' => new ItemMetrics(10, 7),
                'src/Procedural.php' => new ItemMetrics(10, 5),
            ]),
            new CoverageSummary(new ItemMetrics(40, 32), [
                'App\\Alpha' => new ItemMetrics(10, 8),
                'App\\Beta' => new ItemMetrics(10, 8),
                'App\\Deleted' => new ItemMetrics(10, 8),
                'App\\MultiOne' => new ItemMetrics(10, 8),
                'src/Procedural.php' => new ItemMetrics(10, 8),
            ]),
            'abc1234',
        );

        $metadata = new SourceMetadata(itemLocations: [
            'App\\Alpha' => new ItemLocation('src/Alpha.php', 10),
            'App\\Beta' => new ItemLocation('src/Beta.php', 10),
            'App\\MultiOne' => new ItemLocation('src/Multi.php', 5),
            'App\\MultiTwo' => new ItemLocation('src/Multi.php', 20),
        ]);

        // Coverage + Debt must NOT take formatCoverageOnly()
        $diff = new QualityDiff(coverage: $coverageDiff, debt: $debtDiff, metadata: $metadata);

        $consoleOutput = new BufferedOutput();
        $this->createConsoleFormatter()->render($diff, $consoleOutput);
        $console = $consoleOutput->fetch();
        self::assertStringContainsString('Baseline Debt: 12 ➔ 13 (+1 vs abc1234 | phpstan: 13)', $console);
        self::assertStringContainsString('NEW DEBT', $console);
        self::assertStringContainsString('CLEARED', $console);

        $markdown = $this->createMarkdownFormatter()->format($diff);
        self::assertStringContainsString('### 📊 Quality Summary', $markdown);
        self::assertStringContainsString('| 🧱 Baseline Debt | 12 | 13 (phpstan: 13) | 🔴 **+1** |', $markdown);
        self::assertStringContainsString('🧱 Debt', $markdown);
        // App\Alpha maps via SourceMetadata::itemLocations from src/Alpha.php
        self::assertStringContainsString('`App\Alpha`', $markdown);
        self::assertStringContainsString('4 🔴 **+2**', $markdown);
        // App\Deleted is removed everywhere (coverage + debt)
        self::assertStringContainsString('🗑️ ~~`App\Deleted`~~', $markdown);
        self::assertStringContainsString('~~2~~', $markdown);
        // Multi-class file src/Multi.php stays as file row; cleared debt does NOT show deleted-file strikethrough
        self::assertStringContainsString('`src/Multi.php`', $markdown);
        self::assertStringContainsString('`src/Cleared.php`', $markdown);
        self::assertStringNotContainsString('~~`src/Cleared.php`~~', $markdown);
        self::assertStringNotContainsString('🆕 `src/NewDebt.php`', $markdown);

        // Debt-only without baseline
        $noBaseDiff = new QualityDiff(debt: (new DebtDiffer())->diff($currDebt));
        $noBaseConsole = new BufferedOutput();
        $this->createConsoleFormatter()->render($noBaseDiff, $noBaseConsole);
        self::assertStringContainsString('Baseline Debt: 13 (phpstan: 13) — no baseline note found', $noBaseConsole->fetch());
        $noBaseMd = $this->createMarkdownFormatter()->format($noBaseDiff);
        self::assertStringContainsString('🆕 No baseline', $noBaseMd);

        $json = (new JsonFormatter(QualitySerializer::createDefault()))->format($diff);
        self::assertStringContainsString('"debt"', $json);
        self::assertStringContainsString('"project_delta": 1', $json);

        // Unchanged debt with no item-level changes & empty tools
        $unchangedDebt = new DebtSummary();
        $unchangedDiff = new QualityDiff(
            coverage: $coverageDiff,
            debt: new \Sebb\QualityNotes\Diff\DebtDiff($unchangedDebt, $unchangedDebt, 'abc1234'),
        );
        $unchangedConsole = new BufferedOutput();
        $this->createConsoleFormatter()->render($unchangedDiff, $unchangedConsole);
        $unchangedConsoleStr = $unchangedConsole->fetch();
        self::assertStringContainsString('Baseline Debt: 0 (unchanged vs abc1234 | total)', $unchangedConsoleStr);
        self::assertStringContainsString('No item-level baseline debt changes.', $unchangedConsoleStr);

        $unchangedMd = $this->createMarkdownFormatter()->format($unchangedDiff);
        self::assertStringContainsString('| 🧱 Baseline Debt | 0 | 0 | ⚪ Unchanged |', $unchangedMd);

        $flatItemDebtDiff = new \Sebb\QualityNotes\Diff\DebtDiff(
            current: new DebtSummary(tools: ['phpstan' => new ToolDebtSummary(total: 2, items: ['src/Flat.php' => 2])]),
            baseline: new DebtSummary(tools: ['phpstan' => new ToolDebtSummary(total: 2, items: ['src/Flat.php' => 2])]),
            baselineCommit: 'abc1234',
            changedItems: [
                'src/Flat.php' => new \Sebb\QualityNotes\Diff\DebtItemDiff('src/Flat.php', ItemChangeType::Modified, 2, 2),
            ],
        );
        $flatMd = $this->createMarkdownFormatter()->format(new QualityDiff(debt: $flatItemDebtDiff));
        self::assertStringContainsString('| `src/Flat.php` | 2 |', $flatMd);

        // Exact Markdown snapshot & decoded JSON schema shape for debt-only diff
        $snapshotBase = new DebtSummary(tools: ['phpstan' => new ToolDebtSummary(total: 3, items: ['src/Foo.php' => 3])]);
        $snapshotCurr = new DebtSummary(tools: ['phpstan' => new ToolDebtSummary(total: 5, items: ['src/Foo.php' => 5])]);
        $snapshotDiff = new QualityDiff(debt: (new DebtDiffer())->diff($snapshotCurr, $snapshotBase, 'abc1234def'));

        $expectedMarkdown = <<<'MD'
            ### 📊 Quality Summary

            Compared against `abc1234`

            | Metric | Baseline | Current | Change |
            | :--- | ---: | ---: | :--- |
            | 🧱 Baseline Debt | 3 | 5 (phpstan: 5) | 🔴 **+2** |

            <details>
            <summary><strong>Changed Classes / Files</strong> (1)</summary>

            | Class / File | 🧱 Debt |
            | :--- | :--- |
            | `src/Foo.php` | 5 🔴 **+2** |

            </details>

            MD;
        self::assertSame($expectedMarkdown, $this->createMarkdownFormatter()->format($snapshotDiff));

        /** @var array{debt: array{project_delta: int, tool_deltas: array<string, int>, baseline_commit: string, current: array{total: int, tools: array<string, array{total: int, items: array<string, int>}>}, changed_items: array<string, array{name: string, type: string, baseline: ?int, current: ?int, delta: int}>}} $decodedJson */
        $decodedJson = json_decode((new JsonFormatter(QualitySerializer::createDefault()))->format($snapshotDiff), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(2, $decodedJson['debt']['project_delta']);
        self::assertSame(['phpstan' => 2], $decodedJson['debt']['tool_deltas']);
        self::assertSame('abc1234def', $decodedJson['debt']['baseline_commit']);
        self::assertSame(5, $decodedJson['debt']['current']['total']);
        self::assertSame(['src/Foo.php' => 5], $decodedJson['debt']['current']['tools']['phpstan']['items']);
        self::assertSame([
            'delta' => 2,
            'name' => 'src/Foo.php',
            'type' => 'modified',
            'baseline' => 3,
            'current' => 5,
        ], $decodedJson['debt']['changed_items']['src/Foo.php']);
    }

    public function testUnifiedTableAlignsDeptracFqcnAndCombinesWithFilePathDebt(): void
    {
        $baseDebt = new DebtSummary(tools: [
            'deptrac' => new ToolDebtSummary(total: 3, items: [
                'App\\Alpha' => 2,
                'App\\Cleared' => 1,
            ]),
            'phpstan' => new ToolDebtSummary(total: 1, items: [
                'src/Alpha.php' => 1,
            ]),
        ]);
        $currDebt = new DebtSummary(tools: [
            'deptrac' => new ToolDebtSummary(total: 3, items: [
                'App\\Alpha' => 1,
                'App\\NetZero' => 1,
                'App\\NewViolation' => 1,
            ]),
            'phpstan' => new ToolDebtSummary(total: 3, items: [
                'src/Alpha.php' => 2,
                'src/Cleared.php' => 1,
            ]),
        ]);

        // Net-zero case: App\NetZero adds +1 deptrac while src/NetZero.php removes -1 phpstan -> net 0
        $baseWithNetZero = new DebtSummary(tools: [
            'deptrac' => $baseDebt->tools['deptrac'],
            'phpstan' => new ToolDebtSummary(total: 2, items: [
                'src/Alpha.php' => 1,
                'src/NetZero.php' => 1,
            ]),
        ]);

        $metadata = new SourceMetadata(itemLocations: [
            'App\\Alpha' => new ItemLocation('src/Alpha.php', 5),
            'App\\Cleared' => new ItemLocation('src/Cleared.php', 5),
            'App\\NetZero' => new ItemLocation('src/NetZero.php', 5),
            'App\\NewViolation' => new ItemLocation('src/NewViolation.php', 5),
        ]);

        $diff = new QualityDiff(
            debt: (new DebtDiffer())->diff($currDebt, $baseWithNetZero, 'def5678'),
            metadata: $metadata,
        );

        $markdown = $this->createMarkdownFormatter()->format($diff);
        // App\Alpha: deptrac (2->1) + phpstan (1->2) => 3 -> 3 (net 0)
        // App\Cleared: deptrac (1->0) + phpstan (0->1) => 1 -> 1 (net 0)
        // App\NetZero: deptrac (0->1) + phpstan (1->0) => 1 -> 1 (net 0)
        // App\NewViolation: deptrac (0->1) => 1 (NEW +1)
        self::assertStringContainsString('| `App\\NewViolation` | 1 🔴 **+1** |', $markdown);
        self::assertStringContainsString('| `App\\Alpha` | 3 |', $markdown);
        self::assertStringContainsString('| `App\\NetZero` | 1 |', $markdown);

        // Also test combined Added (no baseline) and combined Removed (both cleared)
        $noBaseDiff = new QualityDiff(
            debt: (new DebtDiffer())->diff(
                new DebtSummary(tools: [
                    'deptrac' => new ToolDebtSummary(total: 2, items: ['App\\Alpha' => 2]),
                    'phpstan' => new ToolDebtSummary(total: 3, items: ['src/Alpha.php' => 3]),
                ]),
                new DebtSummary(tools: [
                    'deptrac' => new ToolDebtSummary(total: 1, items: ['App\\Cleared' => 1]),
                    'phpstan' => new ToolDebtSummary(total: 2, items: ['src/Cleared.php' => 2]),
                ]),
                'abc1234',
            ),
            metadata: $metadata,
        );
        $combinedMd = $this->createMarkdownFormatter()->format($noBaseDiff);
        self::assertStringContainsString('| `App\\Alpha` | 5 🔴 **+5** |', $combinedMd);
        self::assertStringContainsString('| `App\\Cleared` | 0 🟢 **-3** |', $combinedMd);
    }

    public function testComplexityBadgeAndSortIgnoreTotalOnlyDeltas(): void
    {
        $totalOnlyUpBase = new ComplexityItemMetrics(2, 20, new ComplexityDistribution(8, 4.0, 5), new ComplexityDistribution(6, 3.0, 4));
        $totalOnlyUpCurr = new ComplexityItemMetrics(3, 30, new ComplexityDistribution(12, 4.0, 5), new ComplexityDistribution(10, 3.3, 4));
        $totalOnlyDownBase = $totalOnlyUpCurr;
        $totalOnlyDownCurr = $totalOnlyUpBase;
        $maxImprovedBase = new ComplexityItemMetrics(2, 40, new ComplexityDistribution(18, 9.0, 15), new ComplexityDistribution(16, 8.0, 13));
        $maxImprovedCurr = new ComplexityItemMetrics(4, 44, new ComplexityDistribution(22, 5.5, 13), new ComplexityDistribution(16, 4.0, 9));
        $mixedMaxBase = new ComplexityItemMetrics(2, 20, new ComplexityDistribution(10, 5.0, 6), new ComplexityDistribution(10, 5.0, 7));
        $mixedMaxCurr = new ComplexityItemMetrics(2, 20, new ComplexityDistribution(11, 5.5, 7), new ComplexityDistribution(8, 4.0, 5));
        $cycOnlyUpBase = new ComplexityItemMetrics(1, 10, new ComplexityDistribution(4, 4.0, 4), new ComplexityDistribution(3, 3.0, 3));
        $cycOnlyUpCurr = new ComplexityItemMetrics(1, 12, new ComplexityDistribution(6, 6.0, 6), new ComplexityDistribution(3, 3.0, 3));
        $cycOnlyDownBase = $cycOnlyUpCurr;
        $cycOnlyDownCurr = $cycOnlyUpBase;

        $totalOnlyUp = new ComplexityItemDiff('App\\TotalOnlyUp', ItemChangeType::Modified, $totalOnlyUpBase, $totalOnlyUpCurr);
        $totalOnlyDown = new ComplexityItemDiff('App\\TotalOnlyDown', ItemChangeType::Modified, $totalOnlyDownBase, $totalOnlyDownCurr);
        $maxImprovedTotalUp = new ComplexityItemDiff('App\\MaxImprovedTotalUp', ItemChangeType::Modified, $maxImprovedBase, $maxImprovedCurr);
        $mixedMax = new ComplexityItemDiff('App\\MixedMax', ItemChangeType::Modified, $mixedMaxBase, $mixedMaxCurr);
        $cycOnlyUp = new ComplexityItemDiff('App\\CycOnlyUp', ItemChangeType::Modified, $cycOnlyUpBase, $cycOnlyUpCurr);
        $cycOnlyDown = new ComplexityItemDiff('App\\CycOnlyDown', ItemChangeType::Modified, $cycOnlyDownBase, $cycOnlyDownCurr);

        $rowTotalOnlyUp = new UnifiedItemRow('App\\TotalOnlyUp', complexityDiff: $totalOnlyUp, currentComplexity: $totalOnlyUpCurr);
        self::assertFalse($rowTotalOnlyUp->isComplexityWorse());
        self::assertFalse($rowTotalOnlyUp->isComplexityBetter());
        self::assertSame(0, $rowTotalOnlyUp->regressionCount());
        self::assertFalse($rowTotalOnlyUp->hasImprovement());

        $rowTotalOnlyDown = new UnifiedItemRow('App\\TotalOnlyDown', complexityDiff: $totalOnlyDown, currentComplexity: $totalOnlyDownCurr);
        self::assertFalse($rowTotalOnlyDown->isComplexityWorse());
        self::assertFalse($rowTotalOnlyDown->isComplexityBetter());
        self::assertSame(0, $rowTotalOnlyDown->regressionCount());
        self::assertFalse($rowTotalOnlyDown->hasImprovement());

        $rowMaxImproved = new UnifiedItemRow('App\\MaxImprovedTotalUp', complexityDiff: $maxImprovedTotalUp, currentComplexity: $maxImprovedCurr);
        self::assertFalse($rowMaxImproved->isComplexityWorse());
        self::assertTrue($rowMaxImproved->isComplexityBetter());
        self::assertSame(0, $rowMaxImproved->regressionCount());
        self::assertTrue($rowMaxImproved->hasImprovement());

        $rowMixedMax = new UnifiedItemRow('App\\MixedMax', complexityDiff: $mixedMax, currentComplexity: $mixedMaxCurr);
        self::assertTrue($rowMixedMax->isComplexityWorse());
        self::assertFalse($rowMixedMax->isComplexityBetter());
        self::assertSame(1, $rowMixedMax->regressionCount());

        $rowCycUp = new UnifiedItemRow('App\\CycOnlyUp', complexityDiff: $cycOnlyUp, currentComplexity: $cycOnlyUpCurr);
        self::assertTrue($rowCycUp->isComplexityWorse());

        $rowCycDown = new UnifiedItemRow('App\\CycOnlyDown', complexityDiff: $cycOnlyDown, currentComplexity: $cycOnlyDownCurr);
        self::assertTrue($rowCycDown->isComplexityBetter());

        $baseItems = [
            'App\\TotalOnlyUp' => $totalOnlyUpBase,
            'App\\TotalOnlyDown' => $totalOnlyDownBase,
            'App\\MaxImprovedTotalUp' => $maxImprovedBase,
            'App\\MixedMax' => $mixedMaxBase,
            'App\\CycOnlyUp' => $cycOnlyUpBase,
            'App\\CycOnlyDown' => $cycOnlyDownBase,
            'App\\RemovedClass' => new ComplexityItemMetrics(1, 5, new ComplexityDistribution(1, 1.0, 1), new ComplexityDistribution(1, 1.0, 1)),
        ];
        $currItems = [
            'App\\TotalOnlyUp' => $totalOnlyUpCurr,
            'App\\TotalOnlyDown' => $totalOnlyDownCurr,
            'App\\MaxImprovedTotalUp' => $maxImprovedCurr,
            'App\\MixedMax' => $mixedMaxCurr,
            'App\\CycOnlyUp' => $cycOnlyUpCurr,
            'App\\CycOnlyDown' => $cycOnlyDownCurr,
        ];
        $proj = new ComplexityProjectMetrics(6, 6, 10, 100, new ComplexityDistribution(25, 2.5, 15), new ComplexityDistribution(20, 2.0, 13));
        $diff = new QualityDiff(
            complexity: (new ComplexityDiffer())->diff(
                new ComplexitySummary($proj, $currItems),
                new ComplexitySummary($proj, $baseItems),
                'abc1234',
            ),
        );

        $markdown = $this->createMarkdownFormatter()->format($diff);
        $expectedOrder = [
            '| `App\\CycOnlyUp` | 🔴 cog 3 (tot 3) · cyc 6 (**+2**, tot 6, **+2**) |',
            '| `App\\MixedMax` | 🔴 cog 5 (**-2**, tot 8, **-2**) · cyc 7 (**+1**, tot 11, **+1**) |',
            '| `App\\MaxImprovedTotalUp` | 🟢 cog 9 (**-4**, tot 16) · cyc 13 (**-2**, tot 22, **+4**) |',
            '| `App\\CycOnlyDown` | 🟢 cog 3 (tot 3) · cyc 4 (**-2**, tot 4, **-2**) |',
            '| `App\\TotalOnlyDown` | cog 4 (tot 6, **-4**) · cyc 5 (tot 8, **-4**) |',
            '| `App\\TotalOnlyUp` | cog 4 (tot 10, **+4**) · cyc 5 (tot 12, **+4**) |',
            '| 🗑️ ~~`App\\RemovedClass`~~ | ~~cog 1 (tot 1) · cyc 1 (tot 1)~~ |',
        ];

        $previousPos = -1;
        foreach ($expectedOrder as $row) {
            $pos = strpos($markdown, $row);
            self::assertNotFalse($pos, sprintf('Expected row not found: %s', $row));
            self::assertGreaterThan($previousPos, $pos, sprintf('Row out of order: %s', $row));
            $previousPos = $pos;
        }
    }

    public function testConsoleStyleHelperZeroGrayAndComplexityDirectionAndEscaping(): void
    {
        $helper = new ConsoleStyleHelper();
        self::assertSame('<fg=gray>0.00</>', $helper->formatColoredFloatDelta(0.0));
        self::assertSame('<fg=gray>0.00</>', $helper->formatColoredFloatDelta(0.0, lowerIsBetter: true));
        self::assertSame('<fg=gray>0</>', $helper->formatColoredIntDelta(0));
        self::assertSame('<fg=gray>0</>', $helper->formatColoredIntDelta(0, lowerIsBetter: true));

        $baseCov = new CoverageSummary(
            new ItemMetrics(20, 18),
            ['App\\Cov<info>' => new ItemMetrics(10, 9)],
        );
        $currCov = new CoverageSummary(
            new ItemMetrics(20, 17),
            ['App\\Cov<info>' => new ItemMetrics(10, 8)],
        );

        $proj = new ComplexityProjectMetrics(3, 3, 6, 60, new ComplexityDistribution(12, 2.0, 5), new ComplexityDistribution(12, 2.0, 5));
        $baseComp = new ComplexitySummary($proj, [
            'App\\CycTotOnly' => new ComplexityItemMetrics(1, 10, new ComplexityDistribution(3, 3.0, 3), new ComplexityDistribution(3, 3.0, 3)),
            'App\\MixedMax<fg=red>' => new ComplexityItemMetrics(2, 20, new ComplexityDistribution(10, 5.0, 6), new ComplexityDistribution(10, 5.0, 7)),
            'App\\CogTotOnly' => new ComplexityItemMetrics(1, 10, new ComplexityDistribution(4, 4.0, 4), new ComplexityDistribution(4, 4.0, 4)),
        ]);
        $currComp = new ComplexitySummary($proj, [
            'App\\CycTotOnly' => new ComplexityItemMetrics(2, 15, new ComplexityDistribution(6, 3.0, 3), new ComplexityDistribution(3, 1.5, 3)),
            'App\\MixedMax<fg=red>' => new ComplexityItemMetrics(2, 20, new ComplexityDistribution(11, 5.5, 7), new ComplexityDistribution(8, 4.0, 5)),
            'App\\CogTotOnly' => new ComplexityItemMetrics(2, 15, new ComplexityDistribution(4, 2.0, 4), new ComplexityDistribution(8, 4.0, 4)),
        ]);

        $baseTypes = $this->createMixedTypeSummary(4, 4, 0, ['App\\Type<info>' => new TypeBucket(4, 4)]);
        $currTypes = $this->createMixedTypeSummary(2, 4, 0, ['App\\Type<info>' => new TypeBucket(2, 4)]);

        $debtDiff = (new DebtDiffer())->diff(
            new DebtSummary(tools: ['phpstan<info>' => new ToolDebtSummary(total: 1, items: ['src/<fg=red>.php' => 1])]),
            new DebtSummary(tools: ['phpstan<info>' => new ToolDebtSummary(total: 0, items: [])]),
            'abc1234',
        );

        $diff = new QualityDiff(
            coverage: (new CoverageDiffer())->diff($currCov, $baseCov, 'abc1234'),
            complexity: (new ComplexityDiffer())->diff($currComp, $baseComp, 'abc1234'),
            types: (new TypeCoverageDiffer())->diff($currTypes, $baseTypes, 'abc1234'),
            debt: $debtDiff,
        );

        $decorated = new BufferedOutput(decorated: true);
        $this->createConsoleFormatter()->render($diff, $decorated);
        $ansi = $decorated->fetch();

        // Mixed-sign max renders red CHANGED and exact green -2 + red cyc +1
        self::assertStringContainsString("\e[31mCHANGED\e[39m", $ansi);
        self::assertStringContainsString("\e[32m-2\e[39m, cyc \e[31m+1\e[39m", $ansi);
        // Total-only deltas render gray UNCHANGED and gray tot +4 / cyc tot +3
        self::assertStringContainsString("\e[90mUNCHANGED\e[39m", $ansi);
        self::assertStringContainsString("\e[90mcyc tot +3\e[39m", $ansi);
        self::assertStringContainsString("\e[90mtot +4\e[39m", $ansi);
        // Recognized Symfony Console tags (<info>, <fg=red>) in dynamic names are escaped and rendered literally
        self::assertStringContainsString('App\\Cov<info>', $ansi);
        self::assertStringContainsString('App\\MixedMax<fg=red>', $ansi);
        self::assertStringContainsString('App\\Type<info>', $ansi);
        self::assertStringContainsString('phpstan<info>: 1', $ansi);
        self::assertStringContainsString('src/<fg=red>.php', $ansi);
    }

    public function testConsoleFormatterSortsComplexityAndTypesTables(): void
    {
        $projComp = new ComplexityProjectMetrics(7, 7, 7, 70, new ComplexityDistribution(14, 2.0, 5), new ComplexityDistribution(14, 2.0, 5));
        $baseComp = new ComplexitySummary($projComp, [
            'App\\ZRemoved' => new ComplexityItemMetrics(1, 5, new ComplexityDistribution(2, 2.0, 2), new ComplexityDistribution(2, 2.0, 2)),
            'App\\ANeutralTot' => new ComplexityItemMetrics(1, 5, new ComplexityDistribution(2, 2.0, 2), new ComplexityDistribution(2, 2.0, 2)),
            'App\\BImproved' => new ComplexityItemMetrics(1, 5, new ComplexityDistribution(2, 2.0, 2), new ComplexityDistribution(5, 5.0, 5)),
            'App\\CWorseTieB' => new ComplexityItemMetrics(1, 5, new ComplexityDistribution(2, 2.0, 2), new ComplexityDistribution(2, 2.0, 2)),
            'App\\CWorseTieA' => new ComplexityItemMetrics(1, 5, new ComplexityDistribution(2, 2.0, 2), new ComplexityDistribution(2, 2.0, 2)),
            'App\\CWorseBig' => new ComplexityItemMetrics(1, 5, new ComplexityDistribution(2, 2.0, 2), new ComplexityDistribution(2, 2.0, 2)),
        ]);
        $currComp = new ComplexitySummary($projComp, [
            'App\\ANeutralTot' => new ComplexityItemMetrics(2, 8, new ComplexityDistribution(4, 2.0, 2), new ComplexityDistribution(4, 2.0, 2)),
            'App\\BImproved' => new ComplexityItemMetrics(1, 5, new ComplexityDistribution(2, 2.0, 2), new ComplexityDistribution(2, 2.0, 2)),
            'App\\CWorseTieB' => new ComplexityItemMetrics(1, 5, new ComplexityDistribution(2, 2.0, 2), new ComplexityDistribution(4, 4.0, 4)),
            'App\\CWorseTieA' => new ComplexityItemMetrics(1, 5, new ComplexityDistribution(2, 2.0, 2), new ComplexityDistribution(4, 4.0, 4)),
            'App\\CWorseBig' => new ComplexityItemMetrics(1, 5, new ComplexityDistribution(2, 2.0, 2), new ComplexityDistribution(6, 6.0, 6)),
            'App\\DAdded' => new ComplexityItemMetrics(1, 5, new ComplexityDistribution(3, 3.0, 3), new ComplexityDistribution(3, 3.0, 3)),
        ]);

        $baseTypes = $this->createMixedTypeSummary(18, 20, 1, [
            'App\\TRemoved' => new TypeBucket(2, 2),
            'App\\TBetter' => new TypeBucket(2, 4),
            'App\\TWorseTieB' => new TypeBucket(4, 4),
            'App\\TWorseTieA' => new TypeBucket(4, 4),
            'App\\TWorseBig' => new TypeBucket(4, 4),
        ]);
        $currTypes = $this->createMixedTypeSummary(18, 20, 1, [
            'App\\TBetter' => new TypeBucket(4, 4),
            'App\\TWorseTieB' => new TypeBucket(3, 4),
            'App\\TWorseTieA' => new TypeBucket(3, 4),
            'App\\TWorseBig' => new TypeBucket(1, 4),
            'App\\TAdded' => new TypeBucket(2, 2),
        ]);

        $diff = new QualityDiff(
            complexity: (new ComplexityDiffer())->diff($currComp, $baseComp, 'abc1234'),
            types: (new TypeCoverageDiffer())->diff($currTypes, $baseTypes, 'abc1234'),
        );

        $out = new BufferedOutput();
        $this->createConsoleFormatter()->render($diff, $out);
        $text = $out->fetch();

        // Complexity order: CWorseBig (+4) -> CWorseTieA (+2) -> CWorseTieB (+2) -> DAdded -> BImproved -> ANeutralTot -> ZRemoved
        $compOrder = ['App\\CWorseBig', 'App\\CWorseTieA', 'App\\CWorseTieB', 'App\\DAdded', 'App\\BImproved', 'App\\ANeutralTot', 'App\\ZRemoved'];
        $prev = -1;
        foreach ($compOrder as $name) {
            $pos = strpos($text, $name);
            self::assertNotFalse($pos);
            self::assertGreaterThan($prev, $pos, "Out of order: $name");
            $prev = $pos;
        }

        // Types order: TWorseBig (-75%) -> TWorseTieA (-25%) -> TWorseTieB (-25%) -> TAdded -> TBetter -> TRemoved
        $typeOrder = ['App\\TWorseBig', 'App\\TWorseTieA', 'App\\TWorseTieB', 'App\\TAdded', 'App\\TBetter', 'App\\TRemoved'];
        $prev = -1;
        foreach ($typeOrder as $name) {
            $pos = strpos($text, $name);
            self::assertNotFalse($pos);
            self::assertGreaterThan($prev, $pos, "Out of order: $name");
            $prev = $pos;
        }
    }

    public function testUnifiedItemRowMixedTieBreakerDebtAddedEverywhereAndMixedDropToZero(): void
    {
        $rowMixedRegressHigh = new UnifiedItemRow(
            'App\\MixedHigh',
            typesDiff: new TypeCoverageItemDiff('App\\MixedHigh', ItemChangeType::Modified, new TypeBucket(4, 4, mixed: 0), new TypeBucket(4, 4, mixed: 3)),
        );
        $rowMixedRegressLow = new UnifiedItemRow(
            'App\\MixedLow',
            typesDiff: new TypeCoverageItemDiff('App\\MixedLow', ItemChangeType::Modified, new TypeBucket(4, 4, mixed: 0), new TypeBucket(4, 4, mixed: 1)),
        );
        self::assertSame(SortTier::Regression, $rowMixedRegressHigh->sortKey()->tier);
        self::assertLessThan(0, $rowMixedRegressHigh->compareTo($rowMixedRegressLow));

        $rowMixedImproveHigh = new UnifiedItemRow(
            'App\\MixedImproveHigh',
            typesDiff: new TypeCoverageItemDiff('App\\MixedImproveHigh', ItemChangeType::Modified, new TypeBucket(4, 4, mixed: 3), new TypeBucket(4, 4, mixed: 0)),
        );
        $rowMixedImproveLow = new UnifiedItemRow(
            'App\\MixedImproveLow',
            typesDiff: new TypeCoverageItemDiff('App\\MixedImproveLow', ItemChangeType::Modified, new TypeBucket(4, 4, mixed: 1), new TypeBucket(4, 4, mixed: 0)),
        );
        self::assertSame(SortTier::Improvement, $rowMixedImproveHigh->sortKey()->tier);
        self::assertLessThan(0, $rowMixedImproveHigh->compareTo($rowMixedImproveLow));

        $addedWithExistingDebt = new UnifiedItemRow(
            'App\\AddedWithDebt',
            coverageDiff: new ItemDiff('App\\AddedWithDebt', ItemChangeType::Added, null, new ItemMetrics(10, 10)),
            currentCoverage: new ItemMetrics(10, 10),
            currentDebt: 2,
        );
        self::assertTrue($addedWithExistingDebt->isAdded());
        self::assertFalse($addedWithExistingDebt->isAddedEverywhere());

        // Markdown unified types cell when percentageDelta !== 0.0 and mixed drops to 0 (1->0 mixed)
        $base = $this->createMixedTypeSummary(4, 6, 1, ['App\\DropMixedToZero' => new TypeBucket(4, 6, mixed: 1)]);
        $curr = $this->createMixedTypeSummary(6, 6, 0, ['App\\DropMixedToZero' => new TypeBucket(6, 6, mixed: 0)]);
        $md = $this->createMarkdownFormatter()->format(new QualityDiff(
            types: (new TypeCoverageDiffer())->diff($curr, $base, 'abc1234'),
        ));
        self::assertStringContainsString('100.00% 🟢 **+33.33%** · **mixed -1** (6/6, 1→0 mixed)', $md);
    }
}
