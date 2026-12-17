<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Diff;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sebb\QualityNotes\Complexity\ComplexityDistribution;
use Sebb\QualityNotes\Complexity\ComplexityProjectMetrics;
use Sebb\QualityNotes\Complexity\ComplexitySummary;
use Sebb\QualityNotes\Coverage\CoverageSummary;
use Sebb\QualityNotes\Coverage\ItemMetrics;
use Sebb\QualityNotes\Debt\DebtSummary;
use Sebb\QualityNotes\Debt\ToolDebtSummary;
use Sebb\QualityNotes\Diff\ComplexityDiffer;
use Sebb\QualityNotes\Diff\CoverageDiffer;
use Sebb\QualityNotes\Diff\DebtDiffer;
use Sebb\QualityNotes\Diff\QualityDiff;
use Sebb\QualityNotes\Diff\QualityGates;
use Sebb\QualityNotes\Diff\TypeCoverageDiffer;
use Sebb\QualityNotes\Types\TypeBucket;
use Sebb\QualityNotes\Types\TypeCoverageMetrics;
use Sebb\QualityNotes\Types\TypeCoverageSummary;

final class QualityGatesTest extends TestCase
{
    public function testValidatePassesAtExactValidBoundariesForAllTwelveOptions(): void
    {
        $zeroGates = new QualityGates(
            failUnder: 0.0,
            maxDrop: 0.0,
            maxCrap: 0.0,
            maxCrapIncrease: 0.0,
            maxCognitiveComplexity: 0,
            maxComplexityIncrease: 0,
            maxCyclomaticComplexity: 0,
            maxCyclomaticIncrease: 0,
            minTypeCoverage: 0.0,
            maxTypeCoverageDrop: 0.0,
            newFileCoverageThreshold: 0.0,
            maxMixedTypes: 0,
            maxMixedTypesIncrease: 0,
            maxDebt: 0,
            maxDebtIncrease: 0,
        );
        $zeroGates->validate(hasClover: true, hasSource: true, hasDebt: true);

        $upperBoundGates = new QualityGates(
            failUnder: 100.0,
            maxDrop: 100.0,
            maxCrap: 500.5,
            maxCrapIncrease: 100.0,
            maxCognitiveComplexity: 100,
            maxComplexityIncrease: 50,
            maxCyclomaticComplexity: 100,
            maxCyclomaticIncrease: 50,
            minTypeCoverage: 100.0,
            maxTypeCoverageDrop: 100.0,
            newFileCoverageThreshold: 100.0,
            maxMixedTypes: 10,
            maxMixedTypesIncrease: 5,
            maxDebt: 10,
            maxDebtIncrease: 5,
        );
        $upperBoundGates->validate(hasClover: true, hasSource: true, hasDebt: true);

        self::assertSame(0.0, $zeroGates->effectiveNewFileCoverageThreshold());
        self::assertSame(100.0, $upperBoundGates->effectiveNewFileCoverageThreshold());
        self::assertSame(0.0, (new QualityGates())->effectiveNewFileCoverageThreshold());
    }

    /**
     * @return iterable<string, array{QualityGates, string}>
     */
    public static function invalidRangeGatesProvider(): iterable
    {
        yield 'failUnder negative' => [new QualityGates(failUnder: -0.01), '--fail-under option must be between 0 and 100'];
        yield 'failUnder above 100' => [new QualityGates(failUnder: 100.01), '--fail-under option must be between 0 and 100'];
        yield 'failUnder NAN' => [new QualityGates(failUnder: NAN), '--fail-under option must be between 0 and 100'];
        yield 'failUnder INF' => [new QualityGates(failUnder: INF), '--fail-under option must be between 0 and 100'];

        yield 'maxDrop negative' => [new QualityGates(maxDrop: -0.01), '--max-drop option must be between 0 and 100'];
        yield 'maxDrop above 100' => [new QualityGates(maxDrop: 100.01), '--max-drop option must be between 0 and 100'];
        yield 'maxDrop NAN' => [new QualityGates(maxDrop: NAN), '--max-drop option must be between 0 and 100'];
        yield 'maxDrop INF' => [new QualityGates(maxDrop: INF), '--max-drop option must be between 0 and 100'];
        yield 'maxDrop -INF' => [new QualityGates(maxDrop: -INF), '--max-drop option must be between 0 and 100'];

        yield 'minTypeCoverage negative' => [new QualityGates(minTypeCoverage: -0.01), '--min-type-coverage option must be between 0 and 100'];
        yield 'minTypeCoverage above 100' => [new QualityGates(minTypeCoverage: 100.01), '--min-type-coverage option must be between 0 and 100'];
        yield 'minTypeCoverage NAN' => [new QualityGates(minTypeCoverage: NAN), '--min-type-coverage option must be between 0 and 100'];
        yield 'minTypeCoverage INF' => [new QualityGates(minTypeCoverage: INF), '--min-type-coverage option must be between 0 and 100'];

        yield 'maxTypeCoverageDrop negative' => [new QualityGates(maxTypeCoverageDrop: -0.01), '--max-type-coverage-drop option must be between 0 and 100'];
        yield 'maxTypeCoverageDrop above 100' => [new QualityGates(maxTypeCoverageDrop: 100.01), '--max-type-coverage-drop option must be between 0 and 100'];
        yield 'maxTypeCoverageDrop NAN' => [new QualityGates(maxTypeCoverageDrop: NAN), '--max-type-coverage-drop option must be between 0 and 100'];
        yield 'maxTypeCoverageDrop INF' => [new QualityGates(maxTypeCoverageDrop: INF), '--max-type-coverage-drop option must be between 0 and 100'];

        yield 'newFileCoverageThreshold negative' => [new QualityGates(newFileCoverageThreshold: -0.01), '--new-file-coverage-threshold option must be between 0 and 100'];
        yield 'newFileCoverageThreshold above 100' => [new QualityGates(newFileCoverageThreshold: 100.01), '--new-file-coverage-threshold option must be between 0 and 100'];
        yield 'newFileCoverageThreshold NAN' => [new QualityGates(newFileCoverageThreshold: NAN), '--new-file-coverage-threshold option must be between 0 and 100'];
        yield 'newFileCoverageThreshold INF' => [new QualityGates(newFileCoverageThreshold: INF), '--new-file-coverage-threshold option must be between 0 and 100'];

        yield 'maxCrap negative' => [new QualityGates(maxCrap: -0.01), '--max-crap option must be greater than or equal to 0'];
        yield 'maxCrap NAN' => [new QualityGates(maxCrap: NAN), '--max-crap option must be greater than or equal to 0'];
        yield 'maxCrap INF' => [new QualityGates(maxCrap: INF), '--max-crap option must be greater than or equal to 0'];

        yield 'maxCrapIncrease negative' => [new QualityGates(maxCrapIncrease: -0.01), '--max-crap-increase option must be greater than or equal to 0'];
        yield 'maxCrapIncrease NAN' => [new QualityGates(maxCrapIncrease: NAN), '--max-crap-increase option must be greater than or equal to 0'];
        yield 'maxCrapIncrease INF' => [new QualityGates(maxCrapIncrease: INF), '--max-crap-increase option must be greater than or equal to 0'];

        yield 'maxCognitiveComplexity negative' => [new QualityGates(maxCognitiveComplexity: -1), '--max-cognitive-complexity option must be greater than or equal to 0'];
        yield 'maxComplexityIncrease negative' => [new QualityGates(maxComplexityIncrease: -1), '--max-complexity-increase option must be greater than or equal to 0'];
        yield 'maxCyclomaticComplexity negative' => [new QualityGates(maxCyclomaticComplexity: -1), '--max-cyclomatic-complexity option must be greater than or equal to 0'];
        yield 'maxCyclomaticIncrease negative' => [new QualityGates(maxCyclomaticIncrease: -1), '--max-cyclomatic-increase option must be greater than or equal to 0'];
        yield 'maxMixedTypes negative' => [new QualityGates(maxMixedTypes: -1), '--max-mixed-types option must be greater than or equal to 0'];
        yield 'maxMixedTypesIncrease negative' => [new QualityGates(maxMixedTypesIncrease: -1), '--max-mixed-types-increase option must be greater than or equal to 0'];
        yield 'maxDebt negative' => [new QualityGates(maxDebt: -1), '--max-debt option must be greater than or equal to 0'];
        yield 'maxDebtIncrease negative' => [new QualityGates(maxDebtIncrease: -1), '--max-debt-increase option must be greater than or equal to 0'];
    }

    #[DataProvider('invalidRangeGatesProvider')]
    public function testValidateRejectsOutOfRangeOrNonFiniteOptions(QualityGates $gates, string $expectedMessage): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($expectedMessage);

        $gates->validate(hasClover: true, hasSource: true, hasDebt: true);
    }

    public function testValidateWhenAllInputsAreAbsent(): void
    {
        // Empty gates pass when no inputs are provided (SnapshotAssembler handles the missing-inputs error)
        (new QualityGates())->validate(hasClover: false, hasSource: false, hasDebt: false);

        try {
            (new QualityGates(failUnder: 80.0))->validate(hasClover: false, hasSource: false, hasDebt: false);
            self::fail('Expected InvalidArgumentException when coverage gate is configured without --clover.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('require --clover', $e->getMessage());
        }

        try {
            (new QualityGates(maxCognitiveComplexity: 10))->validate(hasClover: false, hasSource: false, hasDebt: false);
            self::fail('Expected InvalidArgumentException when source gate is configured without --source.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('require --source', $e->getMessage());
        }

        try {
            (new QualityGates(maxDebt: 5))->validate(hasClover: false, hasSource: false, hasDebt: false);
            self::fail('Expected InvalidArgumentException when debt gate is configured without debt baseline.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('require a baseline option', $e->getMessage());
        }

        // Out-of-range options are also rejected even when all inputs are absent
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('--fail-under option must be between 0 and 100');
        (new QualityGates(failUnder: 150.0))->validate(hasClover: false, hasSource: false, hasDebt: false);
    }

    public function testEvaluateAllCollectsAllFailuresAcrossAndWithinSectionsAndEvaluateDelegatesToFirst(): void
    {
        $diff = new QualityDiff(
            coverage: (new CoverageDiffer())->diff(
                current: new CoverageSummary(project: new ItemMetrics(statements: 100, covered: 70, maxCrap: 42.0)),
                baseline: new CoverageSummary(project: new ItemMetrics(statements: 100, covered: 90, maxCrap: 10.0)),
            ),
            complexity: (new ComplexityDiffer())->diff(
                current: new ComplexitySummary(
                    project: new ComplexityProjectMetrics(
                        files: 1,
                        classes: 1,
                        methods: 1,
                        ncloc: 20,
                        cyclomatic: new ComplexityDistribution(total: 10, avg: 10.0, max: 10),
                        cognitive: new ComplexityDistribution(total: 25, avg: 25.0, max: 25),
                    ),
                ),
                baseline: new ComplexitySummary(
                    project: new ComplexityProjectMetrics(
                        files: 1,
                        classes: 1,
                        methods: 1,
                        ncloc: 20,
                        cyclomatic: new ComplexityDistribution(total: 5, avg: 5.0, max: 5),
                        cognitive: new ComplexityDistribution(total: 10, avg: 10.0, max: 10),
                    ),
                ),
            ),
            types: (new TypeCoverageDiffer())->diff(
                current: new TypeCoverageSummary(
                    project: new TypeCoverageMetrics(
                        typed: 60,
                        total: 100,
                        params: new TypeBucket(60, 100, mixed: 8),
                        returns: new TypeBucket(0, 0, mixed: 0),
                        properties: new TypeBucket(0, 0, mixed: 0),
                        constants: new TypeBucket(0, 0, mixed: 0),
                        mixed: 8,
                    ),
                ),
                baseline: new TypeCoverageSummary(
                    project: new TypeCoverageMetrics(
                        typed: 85,
                        total: 100,
                        params: new TypeBucket(85, 100, mixed: 2),
                        returns: new TypeBucket(0, 0, mixed: 0),
                        properties: new TypeBucket(0, 0, mixed: 0),
                        constants: new TypeBucket(0, 0, mixed: 0),
                        mixed: 2,
                    ),
                ),
            ),
            debt: (new DebtDiffer())->diff(
                current: new DebtSummary(tools: ['phpstan' => new ToolDebtSummary(total: 15)]),
                baseline: new DebtSummary(tools: ['phpstan' => new ToolDebtSummary(total: 5)]),
            ),
        );

        $gates = new QualityGates(
            failUnder: 80.0,
            maxDrop: 5.0,
            maxCrap: 20.0,
            maxCrapIncrease: 5.0,
            maxCognitiveComplexity: 15,
            maxComplexityIncrease: 5,
            maxCyclomaticComplexity: 8,
            maxCyclomaticIncrease: 2,
            minTypeCoverage: 80.0,
            maxTypeCoverageDrop: 5.0,
            maxMixedTypes: 4,
            maxMixedTypesIncrease: 2,
            maxDebt: 10,
            maxDebtIncrease: 3,
        );

        $failures = $gates->evaluateAll($diff);

        self::assertSame([
            'Coverage (70.00%) is below the required minimum threshold of 80.00%.',
            'Coverage dropped by 20.00% (from 90.00% to 70.00%), which exceeds the maximum allowed drop of 5.00%.',
            'Max CRAP index (42.00) exceeds the maximum allowed threshold of 20.00.',
            'Max CRAP index increased by 32.00 (from 10.00 to 42.00), which exceeds the maximum allowed increase of 5.00.',
            'Max cognitive complexity (25) exceeds the maximum allowed threshold of 15.',
            'Max cognitive complexity increased by 15 (from 10 to 25), which exceeds the maximum allowed increase of 5.',
            'Max cyclomatic complexity (10) exceeds the maximum allowed threshold of 8.',
            'Max cyclomatic complexity increased by 5 (from 5 to 10), which exceeds the maximum allowed increase of 2.',
            'Type coverage (60.00%) is below the required minimum threshold of 80.00%.',
            'Type coverage dropped by 25.00% (from 85.00% to 60.00%), which exceeds the maximum allowed drop of 5.00%.',
            'Mixed type declarations (8) exceed the maximum allowed threshold of 4.',
            'Mixed type declarations increased by 6 (from 2 to 8), which exceeds the maximum allowed increase of 2.',
            'Baseline debt (15) exceeds the maximum allowed threshold of 10.',
            'Baseline debt increased by 10 (from 5 to 15), which exceeds the maximum allowed increase of 3.',
        ], $failures);

        self::assertSame($failures[0], $gates->evaluate($diff));
        self::assertSame([], (new QualityGates())->evaluateAll($diff));
        self::assertNull((new QualityGates())->evaluate($diff));
    }

    public function testEvaluatePassesWhenAllThresholdsAreMet(): void
    {
        $diff = new QualityDiff(
            coverage: (new CoverageDiffer())->diff(
                current: new CoverageSummary(project: new ItemMetrics(statements: 100, covered: 85, maxCrap: 10.0)),
                baseline: new CoverageSummary(project: new ItemMetrics(statements: 100, covered: 86, maxCrap: 10.0)),
            ),
            complexity: (new ComplexityDiffer())->diff(
                current: new ComplexitySummary(
                    project: new ComplexityProjectMetrics(
                        files: 1,
                        classes: 1,
                        methods: 1,
                        ncloc: 20,
                        cyclomatic: new ComplexityDistribution(total: 5, avg: 5.0, max: 5),
                        cognitive: new ComplexityDistribution(total: 10, avg: 10.0, max: 10),
                    ),
                ),
                baseline: new ComplexitySummary(
                    project: new ComplexityProjectMetrics(
                        files: 1,
                        classes: 1,
                        methods: 1,
                        ncloc: 20,
                        cyclomatic: new ComplexityDistribution(total: 5, avg: 5.0, max: 5),
                        cognitive: new ComplexityDistribution(total: 9, avg: 9.0, max: 9),
                    ),
                ),
            ),
            types: (new TypeCoverageDiffer())->diff(
                current: new TypeCoverageSummary(
                    project: new TypeCoverageMetrics(
                        typed: 80,
                        total: 100,
                        params: new TypeBucket(80, 100, mixed: 2),
                        returns: new TypeBucket(0, 0, mixed: 0),
                        properties: new TypeBucket(0, 0, mixed: 0),
                        constants: new TypeBucket(0, 0, mixed: 0),
                        mixed: 2,
                    ),
                ),
                baseline: new TypeCoverageSummary(
                    project: new TypeCoverageMetrics(
                        typed: 82,
                        total: 100,
                        params: new TypeBucket(82, 100, mixed: 2),
                        returns: new TypeBucket(0, 0, mixed: 0),
                        properties: new TypeBucket(0, 0, mixed: 0),
                        constants: new TypeBucket(0, 0, mixed: 0),
                        mixed: 2,
                    ),
                ),
            ),
            debt: (new DebtDiffer())->diff(
                current: new DebtSummary(tools: ['phpstan' => new ToolDebtSummary(total: 5)]),
                baseline: new DebtSummary(tools: ['phpstan' => new ToolDebtSummary(total: 5)]),
            ),
        );

        $gates = new QualityGates(
            failUnder: 85.0,
            maxDrop: 1.0,
            maxCrap: 10.0,
            maxCrapIncrease: 0.0,
            maxCognitiveComplexity: 10,
            maxComplexityIncrease: 1,
            maxCyclomaticComplexity: 5,
            maxCyclomaticIncrease: 0,
            minTypeCoverage: 80.0,
            maxTypeCoverageDrop: 2.0,
            maxMixedTypes: 2,
            maxMixedTypesIncrease: 0,
            maxDebt: 5,
            maxDebtIncrease: 0,
        );

        self::assertSame([], $gates->evaluateAll($diff));
        self::assertNull($gates->evaluate($diff));
    }

    public function testEvaluateAllAllowsImprovementsAtZeroMaxDropAndZeroMaxIncreaseAndHandlesNullBaselines(): void
    {
        $zeroToleranceGates = new QualityGates(
            failUnder: 80.0,
            maxDrop: 0.0,
            maxCrap: 10.0,
            maxCrapIncrease: 0.0,
            maxCognitiveComplexity: 10,
            maxComplexityIncrease: 0,
            maxCyclomaticComplexity: 10,
            maxCyclomaticIncrease: 0,
            minTypeCoverage: 80.0,
            maxTypeCoverageDrop: 0.0,
            maxMixedTypes: 2,
            maxMixedTypesIncrease: 0,
            maxDebt: 5,
            maxDebtIncrease: 0,
        );

        // Regression test: improvements must NOT trigger zero-tolerance drop/increase gates (no abs() on deltas)
        $improvedDiff = new QualityDiff(
            coverage: (new CoverageDiffer())->diff(
                current: new CoverageSummary(project: new ItemMetrics(statements: 100, covered: 90, maxCrap: 10.0)),
                baseline: new CoverageSummary(project: new ItemMetrics(statements: 100, covered: 80, maxCrap: 15.0)),
            ),
            complexity: (new ComplexityDiffer())->diff(
                current: new ComplexitySummary(
                    project: new ComplexityProjectMetrics(
                        files: 1,
                        classes: 1,
                        methods: 1,
                        ncloc: 20,
                        cyclomatic: new ComplexityDistribution(total: 5, avg: 5.0, max: 5),
                        cognitive: new ComplexityDistribution(total: 5, avg: 5.0, max: 5),
                    ),
                ),
                baseline: new ComplexitySummary(
                    project: new ComplexityProjectMetrics(
                        files: 1,
                        classes: 1,
                        methods: 1,
                        ncloc: 20,
                        cyclomatic: new ComplexityDistribution(total: 5, avg: 5.0, max: 5),
                        cognitive: new ComplexityDistribution(total: 10, avg: 10.0, max: 10),
                    ),
                ),
            ),
            types: (new TypeCoverageDiffer())->diff(
                current: new TypeCoverageSummary(
                    project: new TypeCoverageMetrics(
                        typed: 90,
                        total: 100,
                        params: new TypeBucket(90, 100, mixed: 1),
                        returns: new TypeBucket(0, 0, mixed: 0),
                        properties: new TypeBucket(0, 0, mixed: 0),
                        constants: new TypeBucket(0, 0, mixed: 0),
                        mixed: 1,
                    ),
                ),
                baseline: new TypeCoverageSummary(
                    project: new TypeCoverageMetrics(
                        typed: 80,
                        total: 100,
                        params: new TypeBucket(80, 100, mixed: 3),
                        returns: new TypeBucket(0, 0, mixed: 0),
                        properties: new TypeBucket(0, 0, mixed: 0),
                        constants: new TypeBucket(0, 0, mixed: 0),
                        mixed: 3,
                    ),
                ),
            ),
            debt: (new DebtDiffer())->diff(
                current: new DebtSummary(tools: ['phpstan' => new ToolDebtSummary(total: 3)]),
                baseline: new DebtSummary(tools: ['phpstan' => new ToolDebtSummary(total: 5)]),
            ),
        );

        self::assertSame([], $zeroToleranceGates->evaluateAll($improvedDiff));
        self::assertNull($zeroToleranceGates->evaluate($improvedDiff));

        // Missing baselines and null optional metrics (maxCrap, mixed) do not trigger false failures or mixed-baseline warnings
        $noBaselineDiff = new QualityDiff(
            coverage: (new CoverageDiffer())->diff(
                current: new CoverageSummary(project: new ItemMetrics(statements: 100, covered: 85, maxCrap: null)),
            ),
            complexity: (new ComplexityDiffer())->diff(
                current: new ComplexitySummary(
                    project: new ComplexityProjectMetrics(
                        files: 1,
                        classes: 1,
                        methods: 1,
                        ncloc: 10,
                        cyclomatic: new ComplexityDistribution(total: 2, avg: 2.0, max: 2),
                        cognitive: new ComplexityDistribution(total: 4, avg: 4.0, max: 4),
                    ),
                ),
            ),
            types: (new TypeCoverageDiffer())->diff(
                current: new TypeCoverageSummary(
                    project: new TypeCoverageMetrics(
                        typed: 85,
                        total: 100,
                        params: new TypeBucket(85, 100),
                        returns: new TypeBucket(0, 0),
                        properties: new TypeBucket(0, 0),
                        constants: new TypeBucket(0, 0),
                        mixed: null,
                    ),
                ),
            ),
            debt: (new DebtDiffer())->diff(
                current: new DebtSummary(tools: ['phpstan' => new ToolDebtSummary(total: 2)]),
            ),
        );

        self::assertSame([], $zeroToleranceGates->evaluateAll($noBaselineDiff));
        self::assertSame([], $zeroToleranceGates->evaluateAll(new QualityDiff()));
        self::assertFalse($zeroToleranceGates->isMissingMixedBaseline($noBaselineDiff));
        self::assertSame(
            [
                'Skipping --max-crap because the Clover report does not include CRAP metrics.',
                'Skipping --max-crap-increase because the Clover report does not include CRAP metrics.',
                'Skipping --max-complexity-increase because no comparable baseline complexity note was found.',
                'Skipping --max-cyclomatic-increase because no comparable baseline complexity note was found.',
                'Skipping --max-debt-increase because no comparable baseline debt note was found.',
            ],
            $zeroToleranceGates->warnings($noBaselineDiff),
        );

        // Current Clover has CRAP, but coverage baseline is missing or lacks CRAP
        $gatesCrapInc = new QualityGates(maxCrapIncrease: 0.0);
        $missingCovBaseDiff = new QualityDiff(
            coverage: (new CoverageDiffer())->diff(
                current: new CoverageSummary(project: new ItemMetrics(statements: 100, covered: 85, maxCrap: 10.0)),
            ),
        );
        self::assertSame(
            ['Skipping --max-crap-increase because no comparable baseline coverage note was found.'],
            $gatesCrapInc->warnings($missingCovBaseDiff),
        );

        $baselineLacksCrapDiff = new QualityDiff(
            coverage: (new CoverageDiffer())->diff(
                current: new CoverageSummary(project: new ItemMetrics(statements: 100, covered: 85, maxCrap: 10.0)),
                baseline: new CoverageSummary(project: new ItemMetrics(statements: 100, covered: 85, maxCrap: null)),
            ),
        );
        self::assertSame(
            ['Skipping --max-crap-increase because the baseline quality note does not include CRAP metrics.'],
            $gatesCrapInc->warnings($baselineLacksCrapDiff),
        );
    }

    public function testZeroToleranceAndZeroAbsoluteGatesFailOnSmallPositiveValues(): void
    {
        $diff = new QualityDiff(
            coverage: (new CoverageDiffer())->diff(
                current: new CoverageSummary(project: new ItemMetrics(statements: 100, covered: 100, maxCrap: 10.01)),
                baseline: new CoverageSummary(project: new ItemMetrics(statements: 100, covered: 100, maxCrap: 10.00)),
            ),
            complexity: (new ComplexityDiffer())->diff(
                current: new ComplexitySummary(
                    project: new ComplexityProjectMetrics(
                        files: 1,
                        classes: 1,
                        methods: 1,
                        ncloc: 10,
                        cyclomatic: new ComplexityDistribution(total: 6, avg: 6.0, max: 6),
                        cognitive: new ComplexityDistribution(total: 0, avg: 0.0, max: 0),
                    ),
                ),
                baseline: new ComplexitySummary(
                    project: new ComplexityProjectMetrics(
                        files: 1,
                        classes: 1,
                        methods: 1,
                        ncloc: 10,
                        cyclomatic: new ComplexityDistribution(total: 5, avg: 5.0, max: 5),
                        cognitive: new ComplexityDistribution(total: 0, avg: 0.0, max: 0),
                    ),
                ),
            ),
        );

        $zeroDeltaGates = new QualityGates(
            maxCrapIncrease: 0.0,
            maxCyclomaticIncrease: 0,
        );
        self::assertSame([
            'Max CRAP index increased by 0.01 (from 10.00 to 10.01), which exceeds the maximum allowed increase of 0.00.',
            'Max cyclomatic complexity increased by 1 (from 5 to 6), which exceeds the maximum allowed increase of 0.',
        ], $zeroDeltaGates->evaluateAll($diff));

        $zeroAbsoluteGates = new QualityGates(
            maxCrap: 0.0,
            maxCyclomaticComplexity: 0,
        );
        $smallPositiveDiff = new QualityDiff(
            coverage: (new CoverageDiffer())->diff(
                current: new CoverageSummary(project: new ItemMetrics(statements: 10, covered: 10, maxCrap: 0.01)),
            ),
            complexity: (new ComplexityDiffer())->diff(
                current: new ComplexitySummary(
                    project: new ComplexityProjectMetrics(
                        files: 1,
                        classes: 1,
                        methods: 1,
                        ncloc: 5,
                        cyclomatic: new ComplexityDistribution(total: 1, avg: 1.0, max: 1),
                        cognitive: new ComplexityDistribution(total: 0, avg: 0.0, max: 0),
                    ),
                ),
            ),
        );
        self::assertSame([
            'Max CRAP index (0.01) exceeds the maximum allowed threshold of 0.00.',
            'Max cyclomatic complexity (1) exceeds the maximum allowed threshold of 0.',
        ], $zeroAbsoluteGates->evaluateAll($smallPositiveDiff));
    }

    public function testWarningsStayQuietWhenGatesDisabledOrDataComplete(): void
    {
        $missingAllDiff = new QualityDiff(
            coverage: (new CoverageDiffer())->diff(
                current: new CoverageSummary(project: new ItemMetrics(statements: 10, covered: 10, maxCrap: null)),
            ),
            complexity: (new ComplexityDiffer())->diff(
                current: new ComplexitySummary(
                    project: new ComplexityProjectMetrics(
                        files: 1,
                        classes: 1,
                        methods: 1,
                        ncloc: 5,
                        cyclomatic: new ComplexityDistribution(total: 1, avg: 1.0, max: 1),
                        cognitive: new ComplexityDistribution(total: 1, avg: 1.0, max: 1),
                    ),
                ),
            ),
        );
        self::assertSame([], (new QualityGates())->warnings($missingAllDiff));

        $completeDiff = new QualityDiff(
            coverage: (new CoverageDiffer())->diff(
                current: new CoverageSummary(project: new ItemMetrics(statements: 10, covered: 10, maxCrap: 5.0)),
                baseline: new CoverageSummary(project: new ItemMetrics(statements: 10, covered: 10, maxCrap: 5.0)),
            ),
            complexity: (new ComplexityDiffer())->diff(
                current: new ComplexitySummary(
                    project: new ComplexityProjectMetrics(
                        files: 1,
                        classes: 1,
                        methods: 1,
                        ncloc: 5,
                        cyclomatic: new ComplexityDistribution(total: 2, avg: 2.0, max: 2),
                        cognitive: new ComplexityDistribution(total: 1, avg: 1.0, max: 1),
                    ),
                ),
                baseline: new ComplexitySummary(
                    project: new ComplexityProjectMetrics(
                        files: 1,
                        classes: 1,
                        methods: 1,
                        ncloc: 5,
                        cyclomatic: new ComplexityDistribution(total: 2, avg: 2.0, max: 2),
                        cognitive: new ComplexityDistribution(total: 1, avg: 1.0, max: 1),
                    ),
                ),
            ),
        );
        $enabledGates = new QualityGates(
            maxCrap: 10.0,
            maxCrapIncrease: 0.0,
            maxComplexityIncrease: 0,
            maxCyclomaticIncrease: 0,
        );
        self::assertSame([], $enabledGates->warnings($completeDiff));

        // Current Clover lacks CRAP while baseline has it
        $currentLacksCrapDiff = new QualityDiff(
            coverage: (new CoverageDiffer())->diff(
                current: new CoverageSummary(project: new ItemMetrics(statements: 10, covered: 10, maxCrap: null)),
                baseline: new CoverageSummary(project: new ItemMetrics(statements: 10, covered: 10, maxCrap: 10.0)),
            ),
        );
        self::assertSame([
            'Skipping --max-crap because the Clover report does not include CRAP metrics.',
            'Skipping --max-crap-increase because the Clover report does not include CRAP metrics.',
        ], $enabledGates->warnings($currentLacksCrapDiff));
    }
}
