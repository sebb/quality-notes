<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Diff;

use InvalidArgumentException;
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
use Sebb\QualityNotes\Diff\CoverageDiffer;
use Sebb\QualityNotes\Diff\DebtDiffer;
use Sebb\QualityNotes\Diff\ItemChangeType;
use Sebb\QualityNotes\Diff\QualityDiff;
use Sebb\QualityNotes\Diff\QualityGates;
use Sebb\QualityNotes\Diff\TypeCoverageDiffer;
use Sebb\QualityNotes\Types\TypeBucket;
use Sebb\QualityNotes\Types\TypeCoverageMetrics;
use Sebb\QualityNotes\Types\TypeCoverageSummary;

final class QualityDifferTest extends TestCase
{
    public function testComplexityDifferDetectsChangesAndDeltas(): void
    {
        $baseline = new ComplexitySummary(
            project: new ComplexityProjectMetrics(
                files: 2,
                classes: 2,
                methods: 4,
                ncloc: 100,
                cyclomatic: new ComplexityDistribution(total: 12, avg: 3.0, max: 6),
                cognitive: new ComplexityDistribution(total: 10, avg: 2.5, max: 8, hotspots: 0),
            ),
            items: [
                'App\A' => new ComplexityItemMetrics(
                    methods: 2,
                    ncloc: 50,
                    cyclomatic: new ComplexityDistribution(total: 6, avg: 3.0, max: 4),
                    cognitive: new ComplexityDistribution(total: 4, avg: 2.0, max: 3, hotspots: 0),
                ),
                'App\Removed' => new ComplexityItemMetrics(
                    methods: 2,
                    ncloc: 50,
                    cyclomatic: new ComplexityDistribution(total: 6, avg: 3.0, max: 6),
                    cognitive: new ComplexityDistribution(total: 6, avg: 3.0, max: 8, hotspots: 0),
                ),
            ],
        );

        $current = new ComplexitySummary(
            project: new ComplexityProjectMetrics(
                files: 2,
                classes: 2,
                methods: 5,
                ncloc: 120,
                cyclomatic: new ComplexityDistribution(total: 15, avg: 3.0, max: 10),
                cognitive: new ComplexityDistribution(total: 22, avg: 4.4, max: 18, hotspots: 1),
            ),
            items: [
                'App\A' => new ComplexityItemMetrics(
                    methods: 3,
                    ncloc: 80,
                    cyclomatic: new ComplexityDistribution(total: 12, avg: 4.0, max: 10),
                    cognitive: new ComplexityDistribution(total: 20, avg: 6.67, max: 18, hotspots: 1),
                ),
                'App\Added' => new ComplexityItemMetrics(
                    methods: 2,
                    ncloc: 40,
                    cyclomatic: new ComplexityDistribution(total: 3, avg: 1.5, max: 2),
                    cognitive: new ComplexityDistribution(total: 2, avg: 1.0, max: 1, hotspots: 0),
                ),
            ],
        );

        $diff = (new ComplexityDiffer())->diff($current, $baseline, 'abcdef123456', commitsBehindTarget: 1);

        self::assertSame(10, $diff->cognitiveMaxDelta);
        self::assertSame(1.9, $diff->cognitiveAvgDelta);
        self::assertSame(1, $diff->cognitiveHotspotsDelta);
        self::assertSame(4, $diff->cyclomaticMaxDelta);
        self::assertSame(20, $diff->nclocDelta);
        self::assertSame(1, $diff->methodsDelta);
        self::assertCount(3, $diff->changedItems);
        self::assertSame(ItemChangeType::Modified, $diff->changedItems['App\A']->type);
        self::assertSame(15, $diff->changedItems['App\A']->cognitiveMaxDelta);
        self::assertSame(ItemChangeType::Added, $diff->changedItems['App\Added']->type);
        self::assertSame(ItemChangeType::Removed, $diff->changedItems['App\Removed']->type);
    }

    public function testTypeCoverageDifferAndCoverageCrapDeltas(): void
    {
        $typeBase = new TypeCoverageSummary(
            project: new TypeCoverageMetrics(
                typed: 16,
                total: 20,
                params: new TypeBucket(8, 10),
                returns: new TypeBucket(6, 8),
                properties: new TypeBucket(2, 2),
                constants: new TypeBucket(0, 0),
            ),
            items: [
                'App\A' => new TypeBucket(16, 20),
            ],
        );

        $typeCurr = new TypeCoverageSummary(
            project: new TypeCoverageMetrics(
                typed: 19,
                total: 20,
                params: new TypeBucket(10, 10),
                returns: new TypeBucket(7, 8),
                properties: new TypeBucket(2, 2),
                constants: new TypeBucket(0, 0),
            ),
            items: [
                'App\A' => new TypeBucket(19, 20),
            ],
        );

        $typeDiff = (new TypeCoverageDiffer())->diff($typeCurr, $typeBase, '1234567');
        self::assertSame(15.0, $typeDiff->projectPercentageDelta);
        self::assertSame(3, $typeDiff->projectTypedDelta);
        self::assertCount(1, $typeDiff->changedItems);
        self::assertSame(15.0, $typeDiff->changedItems['App\A']->percentageDelta);

        $covBase = new CoverageSummary(
            project: new ItemMetrics(100, 80, maxCrap: 35.0, crapHotspots: 1),
            items: ['App\A' => new ItemMetrics(100, 80, maxCrap: 35.0, crapHotspots: 1)],
        );
        $covCurr = new CoverageSummary(
            project: new ItemMetrics(100, 80, maxCrap: 12.0, crapHotspots: 0),
            items: ['App\A' => new ItemMetrics(100, 80, maxCrap: 12.0, crapHotspots: 0)],
        );

        $covDiff = (new CoverageDiffer())->diff($covCurr, $covBase, '1234567');
        self::assertSame(-23.0, $covDiff->projectMaxCrapDelta);
        self::assertSame(-1, $covDiff->projectCrapHotspotsDelta);
        self::assertCount(1, $covDiff->changedItems);
        self::assertSame(-23.0, $covDiff->changedItems['App\A']->maxCrapDelta);
    }

    public function testDiffersHandleNullBaselineAndAddedRemovedTypeItems(): void
    {
        $complexity = new ComplexitySummary(
            project: new ComplexityProjectMetrics(
                files: 1,
                classes: 1,
                methods: 1,
                ncloc: 10,
                cyclomatic: new ComplexityDistribution(total: 1, avg: 1.0, max: 1),
                cognitive: new ComplexityDistribution(total: 0, avg: 0.0, max: 0, hotspots: 0),
            ),
            items: [
                'App\Only' => new ComplexityItemMetrics(
                    methods: 1,
                    ncloc: 10,
                    cyclomatic: new ComplexityDistribution(total: 1, avg: 1.0, max: 1),
                    cognitive: new ComplexityDistribution(total: 0, avg: 0.0, max: 0, hotspots: 0),
                ),
            ],
        );

        $complexityNoBase = (new ComplexityDiffer())->diff($complexity);
        self::assertNull($complexityNoBase->baseline);
        self::assertNull($complexityNoBase->baselineCommit);
        self::assertNull($complexityNoBase->cognitiveMaxDelta);
        self::assertNull($complexityNoBase->cognitiveAvgDelta);
        self::assertNull($complexityNoBase->cognitiveHotspotsDelta);
        self::assertNull($complexityNoBase->cyclomaticMaxDelta);
        self::assertNull($complexityNoBase->cyclomaticAvgDelta);
        self::assertNull($complexityNoBase->nclocDelta);
        self::assertNull($complexityNoBase->methodsDelta);
        self::assertSame([], $complexityNoBase->changedItems);

        $typeBase = new TypeCoverageSummary(
            project: new TypeCoverageMetrics(
                typed: 7,
                total: 10,
                params: new TypeBucket(3, 5),
                returns: new TypeBucket(3, 4),
                properties: new TypeBucket(1, 1),
                constants: new TypeBucket(0, 0),
            ),
            items: [
                'App\Unchanged' => new TypeBucket(2, 2),
                'App\Modified' => new TypeBucket(2, 4),
                'App\Removed' => new TypeBucket(3, 4),
            ],
        );
        $typeCurr = new TypeCoverageSummary(
            project: new TypeCoverageMetrics(
                typed: 8,
                total: 10,
                params: new TypeBucket(4, 5),
                returns: new TypeBucket(3, 4),
                properties: new TypeBucket(1, 1),
                constants: new TypeBucket(0, 0),
            ),
            items: [
                'App\Added' => new TypeBucket(3, 4),
                'App\Unchanged' => new TypeBucket(2, 2),
                'App\Modified' => new TypeBucket(3, 4),
            ],
        );

        $typeNoBase = (new TypeCoverageDiffer())->diff($typeCurr);
        self::assertNull($typeNoBase->baseline);
        self::assertNull($typeNoBase->baselineCommit);
        self::assertNull($typeNoBase->projectPercentageDelta);
        self::assertNull($typeNoBase->projectTypedDelta);
        self::assertNull($typeNoBase->projectTotalDelta);
        self::assertSame([], $typeNoBase->changedItems);

        $typeDiff = (new TypeCoverageDiffer())->diff($typeCurr, $typeBase, 'abc1234');
        self::assertCount(3, $typeDiff->changedItems);
        self::assertSame(ItemChangeType::Added, $typeDiff->changedItems['App\Added']->type);
        self::assertSame(ItemChangeType::Modified, $typeDiff->changedItems['App\Modified']->type);
        self::assertSame(ItemChangeType::Removed, $typeDiff->changedItems['App\Removed']->type);
        self::assertArrayNotHasKey('App\Unchanged', $typeDiff->changedItems);
    }

    public function testTypeCoverageDifferDetectsMixedChangesAndSkipsLegacyNullBaselines(): void
    {
        $makeSummary = static fn (?int $mixedA, ?int $mixedB, ?int $projectMixed): TypeCoverageSummary => new TypeCoverageSummary(
            project: new TypeCoverageMetrics(
                typed: 10,
                total: 10,
                params: new TypeBucket(5, 5, mixed: $projectMixed),
                returns: new TypeBucket(5, 5, mixed: $projectMixed !== null ? 0 : null),
                properties: new TypeBucket(0, 0, mixed: $projectMixed !== null ? 0 : null),
                constants: new TypeBucket(0, 0, mixed: $projectMixed !== null ? 0 : null),
                mixed: $projectMixed,
            ),
            items: [
                'App\Narrowed' => new TypeBucket(5, 5, mixed: $mixedA),
                'App\Unchanged' => new TypeBucket(5, 5, mixed: $mixedB),
            ],
        );

        // Narrowing mixed -> string at unchanged typed/total (5/5) must be detected as Modified
        $base = $makeSummary(2, 1, 3);
        $curr = $makeSummary(0, 1, 1);
        $diff = (new TypeCoverageDiffer())->diff($curr, $base, 'abc1234');

        self::assertSame(-2, $diff->projectMixedDelta);
        self::assertCount(1, $diff->changedItems);
        self::assertArrayHasKey('App\Narrowed', $diff->changedItems);
        self::assertSame(0.0, $diff->changedItems['App\Narrowed']->percentageDelta);
        self::assertSame(-2, $diff->changedItems['App\Narrowed']->mixedDelta);

        // Comparing legacy baseline (mixed: null) against current (mixed: 0 or 2) must NOT flag untouched items
        $legacyBase = $makeSummary(null, null, null);
        $legacyDiff = (new TypeCoverageDiffer())->diff($curr, $legacyBase, 'abc1234');

        self::assertNull($legacyDiff->projectMixedDelta);
        self::assertSame([], $legacyDiff->changedItems);

        // TypeBucket::hasComparableChangesFrom() compares mixed when both sides track it, and add() preserves null when both are legacy null
        $bucketA = new TypeBucket(5, 5, mixed: 1);
        $bucketB = new TypeBucket(5, 5, mixed: 2);
        self::assertFalse($bucketA->hasComparableChangesFrom(new TypeBucket(5, 5, mixed: 1)));
        self::assertTrue($bucketA->hasComparableChangesFrom($bucketB));

        $nullBucket = new TypeBucket(1, 1);
        self::assertNull($nullBucket->add(new TypeBucket(2, 3))->mixed);
        $nullMetrics = TypeCoverageMetrics::fromBuckets($nullBucket, $nullBucket, $nullBucket, $nullBucket);
        self::assertNull($nullMetrics->mixed);
    }

    public function testDebtQualityGatesEvaluateAndValidate(): void
    {
        $gates = new QualityGates(maxDebt: 5, maxDebtIncrease: 1);
        $gates->validate(hasClover: false, hasSource: false, hasDebt: true);

        $baseline = new DebtSummary(tools: ['phpstan' => new ToolDebtSummary(total: 3)]);
        $passingDiff = new QualityDiff(debt: (new DebtDiffer())->diff(
            new DebtSummary(tools: ['phpstan' => new ToolDebtSummary(total: 4)]),
            $baseline,
        ));
        self::assertNull($gates->evaluate($passingDiff));

        $maxDebtExceeded = new QualityDiff(debt: (new DebtDiffer())->diff(
            new DebtSummary(tools: ['phpstan' => new ToolDebtSummary(total: 6)]),
            new DebtSummary(tools: ['phpstan' => new ToolDebtSummary(total: 6)]),
        ));
        self::assertStringContainsString('Baseline debt (6) exceeds', (string) $gates->evaluate($maxDebtExceeded));

        $increaseExceeded = new QualityDiff(debt: (new DebtDiffer())->diff(
            new DebtSummary(tools: ['phpstan' => new ToolDebtSummary(total: 5)]),
            $baseline,
        ));
        self::assertStringContainsString('Baseline debt increased by 2', (string) $gates->evaluate($increaseExceeded));
        self::assertFalse($gates->isMissingDebtBaseline($increaseExceeded));

        $missingDebtBaseDiff = new QualityDiff(debt: (new DebtDiffer())->diff(
            new DebtSummary(tools: ['phpstan' => new ToolDebtSummary(total: 5)]),
        ));
        self::assertTrue($gates->isMissingDebtBaseline($missingDebtBaseDiff));
        self::assertFalse((new QualityGates(maxDebt: 10))->isMissingDebtBaseline($missingDebtBaseDiff));

        $missingBaselineGate = new QualityGates(maxDebt: 1);
        try {
            $missingBaselineGate->validate(hasClover: true, hasSource: false, hasDebt: false);
            self::fail('Expected InvalidArgumentException when debt gate is set without baseline.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('Baseline debt quality gates', $e->getMessage());
        }

        $negativeGate = new QualityGates(maxDebt: -1);
        try {
            $negativeGate->validate(hasClover: false, hasSource: false, hasDebt: true);
            self::fail('Expected InvalidArgumentException for negative maxDebt.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('--max-debt option', $e->getMessage());
        }

        $negativeIncreaseGate = new QualityGates(maxDebtIncrease: -1);
        $this->expectException(InvalidArgumentException::class);
        $negativeIncreaseGate->validate(hasClover: false, hasSource: false, hasDebt: true);
    }

    public function testQualityGatesWarnings(): void
    {
        $gates = new QualityGates(maxMixedTypesIncrease: 0, maxDebtIncrease: 0);
        $bucket = new TypeBucket(0, 0);

        $comparableDiff = new QualityDiff(
            types: (new TypeCoverageDiffer())->diff(
                new TypeCoverageSummary(
                    project: new TypeCoverageMetrics(
                        percentage: 100.0,
                        typed: 10,
                        total: 10,
                        params: $bucket,
                        returns: $bucket,
                        properties: $bucket,
                        constants: $bucket,
                        mixed: 2,
                    ),
                ),
                new TypeCoverageSummary(
                    project: new TypeCoverageMetrics(
                        percentage: 100.0,
                        typed: 10,
                        total: 10,
                        params: $bucket,
                        returns: $bucket,
                        properties: $bucket,
                        constants: $bucket,
                        mixed: 2,
                    ),
                ),
            ),
            debt: (new DebtDiffer())->diff(
                new DebtSummary(tools: ['phpstan' => new ToolDebtSummary(total: 3)]),
                new DebtSummary(tools: ['phpstan' => new ToolDebtSummary(total: 3)]),
            ),
        );
        self::assertSame([], $gates->warnings($comparableDiff));

        $missingMixedDiff = new QualityDiff(
            types: (new TypeCoverageDiffer())->diff(
                new TypeCoverageSummary(
                    project: new TypeCoverageMetrics(
                        percentage: 100.0,
                        typed: 10,
                        total: 10,
                        params: $bucket,
                        returns: $bucket,
                        properties: $bucket,
                        constants: $bucket,
                        mixed: 2,
                    ),
                ),
                new TypeCoverageSummary(
                    project: new TypeCoverageMetrics(
                        percentage: 100.0,
                        typed: 10,
                        total: 10,
                        params: $bucket,
                        returns: $bucket,
                        properties: $bucket,
                        constants: $bucket,
                        mixed: null,
                    ),
                ),
            ),
        );
        self::assertSame(
            ['Skipping --max-mixed-types-increase because the baseline quality note predates mixed-type tracking.'],
            $gates->warnings($missingMixedDiff),
        );

        $missingDebtDiff = new QualityDiff(
            debt: (new DebtDiffer())->diff(
                new DebtSummary(tools: ['phpstan' => new ToolDebtSummary(total: 3)]),
            ),
        );
        self::assertSame(
            ['Skipping --max-debt-increase because no comparable baseline debt note was found.'],
            $gates->warnings($missingDebtDiff),
        );

        $missingBothDiff = new QualityDiff(
            types: $missingMixedDiff->types,
            debt: $missingDebtDiff->debt,
        );
        self::assertSame(
            [
                'Skipping --max-mixed-types-increase because the baseline quality note predates mixed-type tracking.',
                'Skipping --max-debt-increase because no comparable baseline debt note was found.',
            ],
            $gates->warnings($missingBothDiff),
        );
    }

    public function testComplexityDiffPreservesNullHotspotsDeltasForLegacyAddedAndRemoved(): void
    {
        $itemWithHotspots = static fn (?int $hotspots): ComplexityItemMetrics => new ComplexityItemMetrics(
            methods: 1,
            ncloc: 10,
            cyclomatic: new ComplexityDistribution(total: 2, avg: 2.0, max: 2),
            cognitive: new ComplexityDistribution(total: 3, avg: 3.0, max: 3, hotspots: $hotspots),
        );

        // Legacy baseline (hotspots: null) vs current (hotspots: 2)
        $legacyBaseline = $this->makeComplexitySummary(null, [
            'App\LegacyModified' => $itemWithHotspots(null),
            'App\Removed' => $itemWithHotspots(1),
        ]);
        $current = $this->makeComplexitySummary(2, [
            'App\LegacyModified' => $itemWithHotspots(2),
            'App\Added' => $itemWithHotspots(1),
        ]);

        $legacyDiff = (new ComplexityDiffer())->diff($current, $legacyBaseline, 'abc1234');
        self::assertNull($legacyDiff->cognitiveHotspotsDelta);
        self::assertNull($legacyDiff->changedItems['App\LegacyModified']->cognitiveHotspotsDelta);
        self::assertNull($legacyDiff->changedItems['App\Added']->cognitiveHotspotsDelta);
        self::assertNull($legacyDiff->changedItems['App\Removed']->cognitiveHotspotsDelta);

        // Current with null hotspots vs baseline with non-null hotspots
        $legacyCurrent = $this->makeComplexitySummary(null, ['App\LegacyModified' => $itemWithHotspots(null)]);
        $modernBaseline = $this->makeComplexitySummary(1, ['App\LegacyModified' => $itemWithHotspots(1)]);
        $reverseLegacyDiff = (new ComplexityDiffer())->diff($legacyCurrent, $modernBaseline, 'abc1234');
        self::assertNull($reverseLegacyDiff->cognitiveHotspotsDelta);
        self::assertNull($reverseLegacyDiff->changedItems['App\LegacyModified']->cognitiveHotspotsDelta);

        // Both sides non-null compute integer delta, while Added/Removed remain null
        $bothNonNullDiff = (new ComplexityDiffer())->diff(
            $this->makeComplexitySummary(3, [
                'App\Modified' => $itemWithHotspots(3),
                'App\Added' => $itemWithHotspots(2),
            ]),
            $this->makeComplexitySummary(1, [
                'App\Modified' => $itemWithHotspots(1),
                'App\Removed' => $itemWithHotspots(1),
            ]),
            'def5678',
        );
        self::assertSame(2, $bothNonNullDiff->cognitiveHotspotsDelta);
        self::assertSame(2, $bothNonNullDiff->changedItems['App\Modified']->cognitiveHotspotsDelta);
        self::assertNull($bothNonNullDiff->changedItems['App\Added']->cognitiveHotspotsDelta);
        self::assertNull($bothNonNullDiff->changedItems['App\Removed']->cognitiveHotspotsDelta);
    }

    /**
     * @param array<string, ComplexityItemMetrics> $items
     */
    private function makeComplexitySummary(?int $projectHotspots, array $items): ComplexitySummary
    {
        return new ComplexitySummary(
            project: new ComplexityProjectMetrics(
                files: 1,
                classes: 1,
                methods: 1,
                ncloc: 10,
                cyclomatic: new ComplexityDistribution(total: 2, avg: 2.0, max: 2),
                cognitive: new ComplexityDistribution(total: 3, avg: 3.0, max: 3, hotspots: $projectHotspots),
            ),
            items: $items,
        );
    }
}
