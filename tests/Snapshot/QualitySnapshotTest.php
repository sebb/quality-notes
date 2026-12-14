<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Snapshot;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Sebb\QualityNotes\Complexity\ComplexityDistribution;
use Sebb\QualityNotes\Complexity\ComplexityItemMetrics;
use Sebb\QualityNotes\Complexity\ComplexityProjectMetrics;
use Sebb\QualityNotes\Complexity\ComplexitySummary;
use Sebb\QualityNotes\Coverage\CoverageSummary;
use Sebb\QualityNotes\Coverage\ItemMetrics;
use Sebb\QualityNotes\Debt\DebtSummary;
use Sebb\QualityNotes\Debt\ToolDebtSummary;
use Sebb\QualityNotes\Serializer\QualitySerializer;
use Sebb\QualityNotes\Snapshot\ItemLocation;
use Sebb\QualityNotes\Snapshot\MethodHotspot;
use Sebb\QualityNotes\Snapshot\MetricSection;
use Sebb\QualityNotes\Snapshot\QualitySnapshot;
use Sebb\QualityNotes\Snapshot\SourceMetadata;
use Sebb\QualityNotes\Types\TypeBucket;
use Sebb\QualityNotes\Types\TypeCoverageMetrics;
use Sebb\QualityNotes\Types\TypeCoverageSummary;

final class QualitySnapshotTest extends TestCase
{
    public function testDefaultsAndSectionHelpers(): void
    {
        $empty = new QualitySnapshot();

        self::assertSame(1, $empty->version);
        self::assertTrue($empty->isEmpty());
        self::assertFalse($empty->hasSection(MetricSection::Coverage));

        $withCoverage = new QualitySnapshot(
            coverage: new CoverageSummary(new ItemMetrics(statements: 100, covered: 85)),
        );

        self::assertFalse($withCoverage->isEmpty());
        self::assertTrue($withCoverage->hasSection(MetricSection::Coverage));
    }

    public function testSerializationOmitsNullSectionsAndPreservesUnknownTopLevelKeys(): void
    {
        $serializer = QualitySerializer::createDefault();

        $emptyJson = $serializer->serializeSnapshot(new QualitySnapshot());
        $emptyDecoded = json_decode($emptyJson, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($emptyDecoded);
        self::assertEqualsCanonicalizing(['version'], array_keys($emptyDecoded));
        self::assertSame(1, $emptyDecoded['version']);

        $snapshot = new QualitySnapshot(
            coverage: new CoverageSummary(
                project: new ItemMetrics(statements: 50, covered: 40),
                items: ['App\Service\Foo' => new ItemMetrics(statements: 50, covered: 40)],
            ),
        );

        $json = $serializer->serializeSnapshot($snapshot);
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertEqualsCanonicalizing(['version', 'coverage'], array_keys($decoded));
        self::assertEquals($snapshot, $serializer->deserializeSnapshot($json));

        $forwardCompatibleJson = <<<'JSON'
        {
          "version": 1,
          "coverage": {
            "project": {
              "statements": 50,
              "covered": 40,
              "percentage": 80.0
            },
            "items": {}
          },
          "duplication": {
            "project": {
              "percentage": 3.5
            },
            "items": {}
          },
          "future_metric": 123,
          "123": {
            "score": 1
          }
        }
        JSON;

        $deserialized = $serializer->deserializeSnapshot($forwardCompatibleJson);
        self::assertSame(1, $deserialized->version);
        self::assertNotNull($deserialized->coverage);
        self::assertSame(80.0, $deserialized->coverage->project->percentage);

        $merged = $deserialized->merge(new QualitySnapshot(
            coverage: new CoverageSummary(new ItemMetrics(statements: 50, covered: 45)),
        ));
        $mergedJson = $serializer->serializeSnapshot($merged);
        self::assertStringContainsString('"items": {}', $mergedJson);
        $mergedDecoded = json_decode($mergedJson, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($mergedDecoded);
        self::assertEqualsCanonicalizing(['version', 'coverage', 'duplication', 'future_metric', '123'], array_keys($mergedDecoded));
        self::assertSame(123, $mergedDecoded['future_metric']);
        self::assertSame(['score' => 1], $mergedDecoded['123']);
    }

    public function testNumericExtraKeysSurviveMergeWithoutRenumbering(): void
    {
        $serializer = QualitySerializer::createDefault();
        $first = $serializer->deserializeSnapshot('{"version":1,"10":{"score":1},"20":{"score":2}}');
        $second = $serializer->deserializeSnapshot('{"version":1,"20":{"score":9},"30":{"score":3}}');

        $mergedJson = $serializer->serializeSnapshot($first->merge($second));
        $decoded = json_decode($mergedJson, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertEqualsCanonicalizing(['version', '10', '20', '30'], array_keys($decoded));
        self::assertSame(['score' => 1], $decoded['10']);
        self::assertSame(['score' => 9], $decoded['20']);
        self::assertSame(['score' => 3], $decoded['30']);
    }

    public function testRejectsLegacyFlatNoteFormat(): void
    {
        $serializer = QualitySerializer::createDefault();
        $legacyJson = '{"project":{"statements":50,"covered":40,"percentage":80.0},"items":{},"version":1}';

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Legacy flat coverage note format is not supported.');
        $serializer->deserializeSnapshot($legacyJson);
    }

    public function testRejectsZeroAndNegativeVersions(): void
    {
        $serializer = QualitySerializer::createDefault();

        foreach ([0, -1] as $invalidVersion) {
            try {
                $serializer->deserializeSnapshot(sprintf('{"version":%d}', $invalidVersion));
                self::fail(sprintf('Expected InvalidArgumentException for version %d.', $invalidVersion));
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('positive integer "version"', $e->getMessage());
            }
        }
    }

    public function testUnsupportedNewerVersionIsNotEmptyAndRefusesMerge(): void
    {
        $serializer = QualitySerializer::createDefault();
        $v2Json = '{"version":2,"coverage":{"project":{"statements":50,"covered":40,"percentage":80.0}},"complexity":{"max":5}}';

        $v2Snapshot = $serializer->deserializeSnapshot($v2Json);
        self::assertSame(2, $v2Snapshot->version);
        self::assertFalse($v2Snapshot->isEmpty());
        self::assertFalse($v2Snapshot->hasSection(MetricSection::Coverage));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('unsupported schema version');
        $v2Snapshot->merge(new QualitySnapshot(
            coverage: new CoverageSummary(new ItemMetrics(statements: 50, covered: 45)),
        ));
    }

    public function testMergePreservesExistingSectionsAndOverwritesIncomingOnes(): void
    {
        $base = new QualitySnapshot(
            coverage: new CoverageSummary(new ItemMetrics(statements: 100, covered: 80)),
        );

        $preserved = $base->merge(new QualitySnapshot());
        self::assertNotNull($preserved->coverage);
        self::assertSame(80.0, $preserved->coverage->project->percentage);

        $incoming = new QualitySnapshot(
            coverage: new CoverageSummary(new ItemMetrics(statements: 100, covered: 90)),
        );
        $overwritten = $base->merge($incoming);
        self::assertNotNull($overwritten->coverage);
        self::assertSame(90.0, $overwritten->coverage->project->percentage);
    }

    public function testFullThreeSectionRoundTripAndPartialMerge(): void
    {
        $serializer = QualitySerializer::createDefault();

        $coverage = new CoverageSummary(
            project: new ItemMetrics(statements: 100, covered: 88, maxCrap: 14.5, crapHotspots: 0),
            items: ['App\Foo' => new ItemMetrics(statements: 100, covered: 88, maxCrap: 14.5, crapHotspots: 0)],
        );
        $complexity = new ComplexitySummary(
            project: new ComplexityProjectMetrics(
                files: 1,
                classes: 1,
                methods: 3,
                ncloc: 45,
                cyclomatic: new ComplexityDistribution(total: 8, avg: 2.67, max: 4),
                cognitive: new ComplexityDistribution(total: 6, avg: 2.0, max: 4, hotspots: 0),
            ),
            items: [
                'App\Foo' => new ComplexityItemMetrics(
                    methods: 3,
                    ncloc: 45,
                    cyclomatic: new ComplexityDistribution(total: 8, avg: 2.67, max: 4),
                    cognitive: new ComplexityDistribution(total: 6, avg: 2.0, max: 4, hotspots: 0),
                ),
            ],
        );
        $types = new TypeCoverageSummary(
            project: new TypeCoverageMetrics(
                typed: 9,
                total: 10,
                params: new TypeBucket(4, 5),
                returns: new TypeBucket(3, 3),
                properties: new TypeBucket(2, 2),
                constants: new TypeBucket(0, 0),
            ),
            items: [
                'App\Foo' => new TypeBucket(9, 10),
            ],
        );

        $full = new QualitySnapshot(coverage: $coverage, complexity: $complexity, types: $types);
        self::assertTrue($full->hasSection(MetricSection::Coverage));
        self::assertTrue($full->hasSection(MetricSection::Complexity));
        self::assertTrue($full->hasSection(MetricSection::Types));

        $json = $serializer->serializeSnapshot($full);
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertEqualsCanonicalizing(['version', 'coverage', 'complexity', 'types'], array_keys($decoded));
        self::assertEquals($full, $serializer->deserializeSnapshot($json));

        $coverageOnly = new QualitySnapshot(coverage: $coverage);
        $astOnly = new QualitySnapshot(complexity: $complexity, types: $types);
        $merged = $coverageOnly->merge($astOnly);
        self::assertEquals($full, $merged);

        // Unknown top-level keys must preserve all three typed sections during deserialization and merge
        $fullWithExtraJson = $serializer->serializeSnapshot(new QualitySnapshot(
            coverage: $coverage,
            complexity: $complexity,
            types: $types,
            extra: ['duplication' => ['percentage' => 2.5], 'future_metric' => 123],
        ));
        $deserializedWithExtra = $serializer->deserializeSnapshot($fullWithExtraJson);
        self::assertEquals($coverage, $deserializedWithExtra->coverage);
        self::assertEquals($complexity, $deserializedWithExtra->complexity);
        self::assertEquals($types, $deserializedWithExtra->types);
        self::assertArrayHasKey('duplication', $deserializedWithExtra->extra);
        self::assertSame(123, $deserializedWithExtra->extra['future_metric']);

        $reMergedJson = $serializer->serializeSnapshot($deserializedWithExtra->merge(new QualitySnapshot()));
        $reMergedDecoded = json_decode($reMergedJson, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($reMergedDecoded);
        self::assertEqualsCanonicalizing(['version', 'coverage', 'complexity', 'types', 'duplication', 'future_metric'], array_keys($reMergedDecoded));
    }

    public function testAllMetricSectionCasesAreHandledBySnapshotAndSerializer(): void
    {
        $serializer = QualitySerializer::createDefault();
        $coverage = new CoverageSummary(new ItemMetrics(10, 8));
        $complexity = new ComplexitySummary(new ComplexityProjectMetrics(
            files: 1,
            classes: 1,
            methods: 1,
            ncloc: 10,
            cyclomatic: new ComplexityDistribution(total: 1, avg: 1.0, max: 1),
            cognitive: new ComplexityDistribution(total: 0, avg: 0.0, max: 0, hotspots: 0),
        ));
        $types = new TypeCoverageSummary(new TypeCoverageMetrics(
            typed: 2,
            total: 2,
            params: new TypeBucket(1, 1),
            returns: new TypeBucket(1, 1),
            properties: new TypeBucket(0, 0),
            constants: new TypeBucket(0, 0),
        ));

        $debt = new DebtSummary(tools: [
            'phpstan' => new ToolDebtSummary(total: 3, items: ['src/Foo.php' => 3]),
        ]);

        foreach (MetricSection::cases() as $section) {
            $single = match ($section) {
                MetricSection::Coverage => new QualitySnapshot(coverage: $coverage),
                MetricSection::Complexity => new QualitySnapshot(complexity: $complexity),
                MetricSection::Types => new QualitySnapshot(types: $types),
                MetricSection::Debt => new QualitySnapshot(debt: $debt),
            };

            self::assertTrue($single->hasSection($section));
            self::assertFalse($single->isEmpty());

            $merged = (new QualitySnapshot())->merge($single);
            self::assertTrue($merged->hasSection($section));

            $roundTripped = $serializer->deserializeSnapshot($serializer->serializeSnapshot($single));
            self::assertTrue($roundTripped->hasSection($section));
            self::assertSame([], $roundTripped->extra);
        }
    }

    public function testMixedTypeCountsRoundTripAndRemainBackwardCompatibleWithLegacyNotes(): void
    {
        $serializer = QualitySerializer::createDefault();

        $snapshotWithMixed = new QualitySnapshot(
            types: new TypeCoverageSummary(
                project: new TypeCoverageMetrics(
                    typed: 10,
                    total: 10,
                    params: new TypeBucket(4, 4, mixed: 2),
                    returns: new TypeBucket(3, 3, mixed: 0),
                    properties: new TypeBucket(2, 2, mixed: 1),
                    constants: new TypeBucket(1, 1, mixed: 0),
                    mixed: 3,
                ),
                items: [
                    'App\MixedFoo' => new TypeBucket(10, 10, mixed: 3),
                    'App\CleanBar' => new TypeBucket(5, 5, mixed: 0),
                ],
            ),
        );

        $json = $serializer->serializeSnapshot($snapshotWithMixed);
        self::assertStringContainsString('"mixed": 3', $json);
        self::assertStringContainsString('"mixed": 0', $json);

        $roundTripped = $serializer->deserializeSnapshot($json);
        self::assertNotNull($roundTripped->types);
        self::assertSame(3, $roundTripped->types->project->mixed);
        self::assertSame(2, $roundTripped->types->project->params->mixed);
        self::assertSame(0, $roundTripped->types->project->returns->mixed);
        self::assertSame(3, $roundTripped->types->items['App\MixedFoo']->mixed);
        self::assertSame(0, $roundTripped->types->items['App\CleanBar']->mixed);

        $legacyJson = <<<'JSON'
        {
          "version": 1,
          "types": {
            "project": {
              "typed": 8,
              "total": 10,
              "percentage": 80.0,
              "params": {"typed": 4, "total": 5, "percentage": 80.0},
              "returns": {"typed": 4, "total": 5, "percentage": 80.0},
              "properties": {"typed": 0, "total": 0, "percentage": 100.0},
              "constants": {"typed": 0, "total": 0, "percentage": 100.0}
            },
            "items": {
              "App\\Legacy": {"typed": 8, "total": 10, "percentage": 80.0}
            }
          }
        }
        JSON;

        $legacySnapshot = $serializer->deserializeSnapshot($legacyJson);
        self::assertNotNull($legacySnapshot->types);
        self::assertNull($legacySnapshot->types->project->mixed);
        self::assertNull($legacySnapshot->types->project->params->mixed);
        self::assertNull($legacySnapshot->types->items['App\Legacy']->mixed);
        self::assertStringNotContainsString('"mixed"', $serializer->serializeSnapshot($legacySnapshot));
    }

    public function testDebtSectionRoundTripsMergesAndFormatsSummary(): void
    {
        $serializer = QualitySerializer::createDefault();

        $phpstanSnapshot = new QualitySnapshot(
            debt: new DebtSummary(tools: [
                'phpstan' => new ToolDebtSummary(total: 5, items: ['src/Bar.php' => 2, 'src/Foo.php' => 3]),
            ]),
        );

        $json = $serializer->serializeSnapshot($phpstanSnapshot);
        self::assertStringContainsString('"debt"', $json);
        self::assertStringContainsString('"phpstan"', $json);

        $roundTripped = $serializer->deserializeSnapshot($json);
        self::assertSame([], $roundTripped->extra);
        self::assertNotNull($roundTripped->debt);
        self::assertSame(5, $roundTripped->debt->total);
        self::assertSame(['src/Bar.php' => 2, 'src/Foo.php' => 3], $roundTripped->debt->tools['phpstan']->items);

        $psalmSnapshot = new QualitySnapshot(
            debt: new DebtSummary(tools: [
                'psalm' => new ToolDebtSummary(total: 4, items: ['src/Baz.php' => 4]),
            ]),
        );

        $merged = $roundTripped->merge($psalmSnapshot);
        self::assertNotNull($merged->debt);
        self::assertSame(9, $merged->debt->total);
        self::assertSame(['phpstan', 'psalm'], array_keys($merged->debt->tools));
        self::assertSame('debt 9 (phpstan: 5, psalm: 4)', $merged->formatSummary());

        // Re-recording phpstan replaces phpstan while preserving psalm
        $updatedPhpStan = new QualitySnapshot(
            debt: new DebtSummary(tools: [
                'phpstan' => new ToolDebtSummary(total: 2, items: ['src/Foo.php' => 2]),
            ]),
        );
        $reMerged = $merged->merge($updatedPhpStan);
        self::assertNotNull($reMerged->debt);
        self::assertSame(6, $reMerged->debt->total);
        self::assertSame(2, $reMerged->debt->tools['phpstan']->total);
        self::assertSame(4, $reMerged->debt->tools['psalm']->total);

        $emptyToolsDebt = new QualitySnapshot(debt: new DebtSummary());
        self::assertSame('debt 0', $emptyToolsDebt->formatSummary());
    }

    public function testFormatSummaryRendersComplexityAndTypesIndependently(): void
    {
        $complexityOnly = new QualitySnapshot(
            complexity: new ComplexitySummary(new ComplexityProjectMetrics(
                files: 1,
                classes: 1,
                methods: 2,
                ncloc: 20,
                cyclomatic: new ComplexityDistribution(total: 4, avg: 2.0, max: 3),
                cognitive: new ComplexityDistribution(total: 7, avg: 3.5, max: 5, hotspots: 0),
            )),
        );
        self::assertSame('cognitive max 5 / avg 3.50', $complexityOnly->formatSummary());

        $typesOnly = new QualitySnapshot(
            types: new TypeCoverageSummary(new TypeCoverageMetrics(
                typed: 8,
                total: 10,
                params: new TypeBucket(4, 5),
                returns: new TypeBucket(4, 5),
                properties: new TypeBucket(0, 0),
                constants: new TypeBucket(0, 0),
            )),
        );
        self::assertSame('types 80.00% (8/10)', $typesOnly->formatSummary());

        $typesWithMixed = new QualitySnapshot(
            types: new TypeCoverageSummary(new TypeCoverageMetrics(
                typed: 8,
                total: 10,
                params: new TypeBucket(4, 5, mixed: 1),
                returns: new TypeBucket(4, 5, mixed: 1),
                properties: new TypeBucket(0, 0),
                constants: new TypeBucket(0, 0),
                mixed: 2,
            )),
        );
        self::assertSame('types 80.00% (8/10, 2 mixed)', $typesWithMixed->formatSummary());

        $combined = $complexityOnly->merge($typesWithMixed);
        self::assertSame('cognitive max 5 / avg 3.50; types 80.00% (8/10, 2 mixed)', $combined->formatSummary());
    }

    public function testCoverageOnlyMergePrefersIncomingLocationsWhileKeepingAstPrecedence(): void
    {
        $coverageA = new QualitySnapshot(
            coverage: new CoverageSummary(new ItemMetrics(statements: 10, covered: 8)),
            metadata: new SourceMetadata(itemLocations: [
                'App\Moved' => new ItemLocation('old/path.php', 1),
                'App\ExistingOnly' => new ItemLocation('existing/path.php', 1),
            ]),
        );
        $coverageB = new QualitySnapshot(
            coverage: new CoverageSummary(new ItemMetrics(statements: 10, covered: 9)),
            metadata: new SourceMetadata(itemLocations: [
                'App\Moved' => new ItemLocation('new/path.php', 1),
                'App\IncomingOnly' => new ItemLocation('incoming/path.php', 1),
            ]),
        );

        $merged = $coverageA->merge($coverageB);
        self::assertSame('new/path.php', $merged->metadata->itemLocations['App\Moved']->path);
        self::assertSame('existing/path.php', $merged->metadata->itemLocations['App\ExistingOnly']->path);
        self::assertSame('incoming/path.php', $merged->metadata->itemLocations['App\IncomingOnly']->path);

        $ast = new QualitySnapshot(
            complexity: new ComplexitySummary(new ComplexityProjectMetrics(
                files: 1,
                classes: 1,
                methods: 1,
                ncloc: 10,
                cyclomatic: new ComplexityDistribution(total: 1, avg: 1.0, max: 1),
                cognitive: new ComplexityDistribution(total: 0, avg: 0.0, max: 0, hotspots: 0),
            )),
            metadata: new SourceMetadata(itemLocations: [
                'App\Moved' => new ItemLocation('ast/path.php', 7),
            ]),
        );

        $astThenCoverage = $ast->merge($coverageB);
        self::assertSame('ast/path.php', $astThenCoverage->metadata->itemLocations['App\Moved']->path);
        self::assertSame(7, $astThenCoverage->metadata->itemLocations['App\Moved']->line);
        self::assertSame('incoming/path.php', $astThenCoverage->metadata->itemLocations['App\IncomingOnly']->path);

        $coverageThenAst = $coverageB->merge($ast);
        self::assertSame('ast/path.php', $coverageThenAst->metadata->itemLocations['App\Moved']->path);
        self::assertSame(7, $coverageThenAst->metadata->itemLocations['App\Moved']->line);
        self::assertSame('incoming/path.php', $coverageThenAst->metadata->itemLocations['App\IncomingOnly']->path);
    }

    public function testMergePreservesMetadataAndPrefersExactAstLocations(): void
    {
        $crapHotspot = new MethodHotspot('App\Foo', 'bar', 'src/Foo.php', 12, 35.0);
        $cognitiveHotspot = new MethodHotspot('App\Foo', 'baz', 'src/Foo.php', 24, 18.0);

        $coverageOnly = new QualitySnapshot(
            coverage: new CoverageSummary(new ItemMetrics(statements: 20, covered: 15)),
            metadata: new SourceMetadata(
                itemLocations: [
                    'App\Foo' => new ItemLocation('src/Foo.php', 1),
                    'App\CoverageOnly' => new ItemLocation('src/CoverageOnly.php', 1),
                ],
                crapHotspots: [$crapHotspot],
            ),
        );

        $astOnly = new QualitySnapshot(
            complexity: new ComplexitySummary(new ComplexityProjectMetrics(
                files: 1,
                classes: 1,
                methods: 2,
                ncloc: 30,
                cyclomatic: new ComplexityDistribution(total: 5, avg: 2.5, max: 3),
                cognitive: new ComplexityDistribution(total: 18, avg: 9.0, max: 18, hotspots: 1),
            )),
            metadata: new SourceMetadata(
                itemLocations: [
                    'App\Foo' => new ItemLocation('src/Foo.php', 7),
                    'App\AstOnly' => new ItemLocation('src/AstOnly.php', 5),
                ],
                cognitiveHotspots: [$cognitiveHotspot],
            ),
        );

        // Merging coverage -> AST and AST -> coverage both prefer AST line 7 for App\Foo
        foreach ([$coverageOnly->merge($astOnly), $astOnly->merge($coverageOnly)] as $merged) {
            self::assertSame(7, $merged->metadata->itemLocations['App\Foo']->line);
            self::assertSame(1, $merged->metadata->itemLocations['App\CoverageOnly']->line);
            self::assertSame(5, $merged->metadata->itemLocations['App\AstOnly']->line);
            self::assertSame([$cognitiveHotspot], $merged->metadata->cognitiveHotspots);
            self::assertSame([$crapHotspot], $merged->metadata->crapHotspots);
        }

        // Overwriting coverage replaces stale crapHotspots while keeping cognitiveHotspots
        $newCrapHotspot = new MethodHotspot('App\Foo', 'qux', 'src/Foo.php', 40, 42.0);
        $updatedCoverage = new QualitySnapshot(
            coverage: new CoverageSummary(new ItemMetrics(statements: 20, covered: 18)),
            metadata: new SourceMetadata(
                itemLocations: ['App\Foo' => new ItemLocation('src/Foo.php', 1)],
                crapHotspots: [$newCrapHotspot],
            ),
        );

        $combined = $coverageOnly->merge($astOnly);
        $reMerged = $combined->merge($updatedCoverage);
        self::assertSame(7, $reMerged->metadata->itemLocations['App\Foo']->line);
        self::assertSame([$cognitiveHotspot], $reMerged->metadata->cognitiveHotspots);
        self::assertSame([$newCrapHotspot], $reMerged->metadata->crapHotspots);

        // Overwriting complexity replaces stale cognitiveHotspots while keeping crapHotspots
        $newCognitiveHotspot = new MethodHotspot('App\Foo', 'next', 'src/Foo.php', 50, 21.0);
        $updatedAst = new QualitySnapshot(
            complexity: $astOnly->complexity,
            metadata: new SourceMetadata(
                itemLocations: ['App\Foo' => new ItemLocation('src/Foo.php', 9)],
                cognitiveHotspots: [$newCognitiveHotspot],
            ),
        );

        $reMergedAst = $reMerged->merge($updatedAst);
        self::assertSame(9, $reMergedAst->metadata->itemLocations['App\Foo']->line);
        self::assertSame([$newCognitiveHotspot], $reMergedAst->metadata->cognitiveHotspots);
        self::assertSame([$newCrapHotspot], $reMergedAst->metadata->crapHotspots);
    }
}
