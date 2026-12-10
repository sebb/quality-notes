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
use Sebb\QualityNotes\Diff\ComplexityDiff;
use Sebb\QualityNotes\Diff\ComplexityItemDiff;
use Sebb\QualityNotes\Diff\CoverageDiff;
use Sebb\QualityNotes\Diff\DebtDiffer;
use Sebb\QualityNotes\Diff\ItemChangeType;
use Sebb\QualityNotes\Diff\ItemDiff;
use Sebb\QualityNotes\Diff\QualityDiff;
use Sebb\QualityNotes\Diff\TypeCoverageDiff;
use Sebb\QualityNotes\Diff\TypeCoverageItemDiff;
use Sebb\QualityNotes\Report\CodeQualityFindingCollector;
use Sebb\QualityNotes\Report\CodeQualitySeverity;
use Sebb\QualityNotes\Report\GitLabCodeQualityFormatter;
use Sebb\QualityNotes\Report\SarifFormatter;
use Sebb\QualityNotes\Snapshot\ItemLocation;
use Sebb\QualityNotes\Snapshot\MethodHotspot;
use Sebb\QualityNotes\Snapshot\SourceMetadata;
use Sebb\QualityNotes\Types\TypeBucket;
use Sebb\QualityNotes\Types\TypeCoverageMetrics;
use Sebb\QualityNotes\Types\TypeCoverageSummary;

final class SarifFormatterTest extends TestCase
{
    public function testEmptyDiffOutputsValidEmptySarifEnvelope(): void
    {
        $report = $this->createFormatter()->format(new QualityDiff());

        self::assertSame(0, $report->skippedNonRelativePaths);

        $decoded = $this->decodeSarif($report->json);
        self::assertSame('https://json.schemastore.org/sarif-2.1.0.json', $decoded['$schema']);
        self::assertSame('2.1.0', $decoded['version']);
        self::assertCount(1, $decoded['runs']);

        $driver = $decoded['runs'][0]['tool']['driver'];
        self::assertSame('quality-notes', $driver['name']);
        self::assertSame('https://github.com/sebb/quality-notes', $driver['informationUri']);
        self::assertArrayNotHasKey('version', $driver);
        self::assertSame([], $driver['rules']);
        self::assertSame([], $decoded['runs'][0]['results']);
    }

    public function testFormatsAllFindingTypesWithDeduplicatedSortedRulesAndMatchingFingerprints(): void
    {
        $metadata = new SourceMetadata(
            itemLocations: [
                'App\Service\OrderService' => new ItemLocation('src/Service/OrderService.php', 12),
                'App\Service\NewService' => new ItemLocation('src/Service/NewService.php', 8),
                'App\Service\TinyNewService' => new ItemLocation('src/Service/TinyNewService.php', 5),
                'App\Service\TypedService' => new ItemLocation('src/Service/TypedService.php', 14),
                'src/helpers.php' => new ItemLocation('src/helpers.php', 1),
            ],
            cognitiveHotspots: [
                new MethodHotspot('App\Service\OrderService', 'process', 'src/Service/OrderService.php', 45, 32.0),
                new MethodHotspot('src/helpers.php', 'helperFn', 'src/helpers.php', 20, 17.0),
            ],
            crapHotspots: [
                new MethodHotspot('App\Service\OrderService', 'process', 'src/Service/OrderService.php', 45, 65.5),
                new MethodHotspot('src/helpers.php', 'helperFn', 'src/helpers.php', 20, 35.0),
            ],
        );

        $coverageDiff = new CoverageDiff(
            baseline: new CoverageSummary(new ItemMetrics(100, 90)),
            current: new CoverageSummary(new ItemMetrics(100, 75, maxCrap: 65.5, crapHotspots: 2)),
            changedItems: [
                'App\Service\OrderService' => new ItemDiff(
                    'App\Service\OrderService',
                    ItemChangeType::Modified,
                    new ItemMetrics(50, 45),
                    new ItemMetrics(50, 38), // -14% -> major -> warning
                ),
                'App\Service\NewService' => new ItemDiff(
                    'App\Service\NewService',
                    ItemChangeType::Added,
                    null,
                    new ItemMetrics(20, 0), // 0% -> major -> warning
                ),
                'App\Service\TinyNewService' => new ItemDiff(
                    'App\Service\TinyNewService',
                    ItemChangeType::Added,
                    null,
                    new ItemMetrics(20, 10), // 50% < 80% -> minor -> note
                ),
            ],
        );

        $emptyProjectMetrics = new ComplexityProjectMetrics(
            0,
            0,
            0,
            0,
            new ComplexityDistribution(0, 0.0, 0, 0),
            new ComplexityDistribution(0, 0.0, 0, 0),
        );
        $complexityDiff = new ComplexityDiff(
            baseline: new ComplexitySummary($emptyProjectMetrics),
            current: new ComplexitySummary(new ComplexityProjectMetrics(
                1,
                2,
                10,
                200,
                new ComplexityDistribution(15, 7.5, 10, 0),
                new ComplexityDistribution(32, 16.0, 32, 1),
            )),
            changedItems: [
                'App\Service\OrderService' => new ComplexityItemDiff(
                    'App\Service\OrderService',
                    ItemChangeType::Modified,
                    new ComplexityItemMetrics(2, 100, new ComplexityDistribution(10, 5.0, 10, 0), new ComplexityDistribution(10, 5.0, 10, 0)),
                    new ComplexityItemMetrics(2, 120, new ComplexityDistribution(15, 7.5, 15, 0), new ComplexityDistribution(32, 16.0, 32, 1)),
                ),
            ],
        );

        $typesDiff = new TypeCoverageDiff(
            baseline: new TypeCoverageSummary(TypeCoverageMetrics::empty()),
            current: new TypeCoverageSummary(TypeCoverageMetrics::empty()),
            changedItems: [
                'App\Service\TypedService' => new TypeCoverageItemDiff(
                    'App\Service\TypedService',
                    ItemChangeType::Modified,
                    new TypeBucket(10, 10, mixed: 0),
                    new TypeBucket(8, 10, mixed: 2), // -20% -> major, +2 mixed -> minor
                ),
            ],
        );

        $diff = new QualityDiff(
            coverage: $coverageDiff,
            complexity: $complexityDiff,
            types: $typesDiff,
            metadata: $metadata,
        );

        $sarifReport = $this->createFormatter()->format($diff, newFileCoverageThreshold: 80.0);
        $gitlabReport = (new GitLabCodeQualityFormatter(new CodeQualityFindingCollector()))->format($diff, newFileCoverageThreshold: 80.0);

        /** @var list<array{fingerprint: string, check_name: string}> $gitlabFindings */
        $gitlabFindings = json_decode($gitlabReport->json, true, 512, JSON_THROW_ON_ERROR);
        $decoded = $this->decodeSarif($sarifReport->json);

        $rules = $decoded['runs'][0]['tool']['driver']['rules'];
        $ruleIds = array_column($rules, 'id');
        self::assertSame([
            'quality-notes/cognitive-complexity-hotspot',
            'quality-notes/coverage-regression',
            'quality-notes/crap-hotspot',
            'quality-notes/low-new-file-coverage',
            'quality-notes/mixed-type-increase',
            'quality-notes/type-coverage-regression',
        ], $ruleIds);

        self::assertSame('Cognitive complexity hotspot', $rules[0]['shortDescription']['text']);
        self::assertSame('Coverage regression', $rules[1]['shortDescription']['text']);
        self::assertSame('CRAP index hotspot', $rules[2]['shortDescription']['text']);
        self::assertSame('Low new file coverage', $rules[3]['shortDescription']['text']);
        self::assertSame('Mixed type increase', $rules[4]['shortDescription']['text']);
        self::assertSame('Type coverage regression', $rules[5]['shortDescription']['text']);

        $results = $decoded['runs'][0]['results'];
        self::assertCount(count($gitlabFindings), $results);

        foreach ($results as $index => $result) {
            self::assertSame($gitlabFindings[$index]['check_name'], $result['ruleId']);
            self::assertSame(
                $gitlabFindings[$index]['fingerprint'],
                $result['partialFingerprints']['primaryLocationLineHash'],
            );
        }

        // Verify unchanged file hotspot is included (no hotspot-to-changed-files filtering)
        $helperResults = array_values(array_filter(
            $results,
            static fn (array $r): bool => $r['locations'][0]['physicalLocation']['artifactLocation']['uri'] === 'src/helpers.php',
        ));
        self::assertCount(2, $helperResults);
        self::assertSame('warning', $helperResults[0]['level']);
        self::assertSame(20, $helperResults[0]['locations'][0]['physicalLocation']['region']['startLine']);

        // Verify Critical hotspot maps to error, Minor regression maps to note
        $orderCritical = array_values(array_filter(
            $results,
            static fn (array $r): bool => $r['ruleId'] === 'quality-notes/cognitive-complexity-hotspot'
                && $r['locations'][0]['physicalLocation']['artifactLocation']['uri'] === 'src/Service/OrderService.php',
        ));
        self::assertCount(1, $orderCritical);
        self::assertSame('error', $orderCritical[0]['level']);
        self::assertSame(45, $orderCritical[0]['locations'][0]['physicalLocation']['region']['startLine']);

        $tinyNew = array_values(array_filter(
            $results,
            static fn (array $r): bool => $r['ruleId'] === 'quality-notes/low-new-file-coverage'
                && $r['locations'][0]['physicalLocation']['artifactLocation']['uri'] === 'src/Service/TinyNewService.php',
        ));
        self::assertCount(1, $tinyNew);
        self::assertSame('note', $tinyNew[0]['level']);
    }

    public function testMapSeverityCoversAllCases(): void
    {
        self::assertSame('error', SarifFormatter::mapSeverity(CodeQualitySeverity::Blocker));
        self::assertSame('error', SarifFormatter::mapSeverity(CodeQualitySeverity::Critical));
        self::assertSame('warning', SarifFormatter::mapSeverity(CodeQualitySeverity::Major));
        self::assertSame('note', SarifFormatter::mapSeverity(CodeQualitySeverity::Minor));
        self::assertSame('note', SarifFormatter::mapSeverity(CodeQualitySeverity::Info));
    }

    public function testEncodesSpecialCharactersInArtifactUriSegments(): void
    {
        self::assertSame(
            'src/My%20Dir/file%231%3Fv%3D100%25/Caf%C3%A9_test-1.0~a.php',
            SarifFormatter::encodeArtifactUri('src/My Dir/file#1?v=100%/Café_test-1.0~a.php'),
        );

        $diff = new QualityDiff(
            complexity: new ComplexityDiff(current: new ComplexitySummary(new ComplexityProjectMetrics(0, 0, 0, 0, new ComplexityDistribution(0, 0.0, 0, 0), new ComplexityDistribution(0, 0.0, 0, 0)))),
            metadata: new SourceMetadata(
                cognitiveHotspots: [
                    new MethodHotspot('App\Foo', 'bar', 'src/My Dir/Foo#1.php', 10, 20.0),
                ],
            ),
        );

        $report = $this->createFormatter()->format($diff);
        $decoded = $this->decodeSarif($report->json);

        self::assertSame(
            'src/My%20Dir/Foo%231.php',
            $decoded['runs'][0]['results'][0]['locations'][0]['physicalLocation']['artifactLocation']['uri'],
        );
    }

    public function testSkipsNonRepositoryRelativePaths(): void
    {
        $diff = new QualityDiff(
            complexity: new ComplexityDiff(current: new ComplexitySummary(new ComplexityProjectMetrics(0, 0, 0, 0, new ComplexityDistribution(0, 0.0, 0, 0), new ComplexityDistribution(0, 0.0, 0, 0)))),
            metadata: new SourceMetadata(
                cognitiveHotspots: [
                    new MethodHotspot('App\Abs', 'a', '/abs/path.php', 10, 20.0),
                    new MethodHotspot('App\Win', 'b', 'C:\repo\Win.php', 10, 20.0),
                    new MethodHotspot('App\Parent', 'c', '../outside.php', 10, 20.0),
                ],
            ),
        );

        $report = $this->createFormatter()->format($diff);
        self::assertSame(3, $report->skippedNonRelativePaths);

        $decoded = $this->decodeSarif($report->json);
        self::assertSame([], $decoded['runs'][0]['tool']['driver']['rules']);
        self::assertSame([], $decoded['runs'][0]['results']);
    }

    public function testEmitsBaselineDebtIncreaseIntoSarifResults(): void
    {
        $base = new DebtSummary(tools: ['phpstan' => new ToolDebtSummary(total: 2, items: ['src/Foo.php' => 2])]);
        $curr = new DebtSummary(tools: ['phpstan' => new ToolDebtSummary(total: 7, items: ['src/Foo.php' => 7])]);

        $report = $this->createFormatter()->format(new QualityDiff(
            debt: (new DebtDiffer())->diff($curr, $base, 'abc1234'),
        ));

        $decoded = $this->decodeSarif($report->json);
        self::assertCount(1, $decoded['runs'][0]['results']);
        self::assertSame('quality-notes/baseline-debt-increase', $decoded['runs'][0]['results'][0]['ruleId']);
        self::assertSame('warning', $decoded['runs'][0]['results'][0]['level']);
        self::assertSame('src/Foo.php', $decoded['runs'][0]['results'][0]['locations'][0]['physicalLocation']['artifactLocation']['uri']);
    }

    private function createFormatter(): SarifFormatter
    {
        return new SarifFormatter(new CodeQualityFindingCollector());
    }

    /**
     * @return array{
     *     '$schema': string,
     *     version: string,
     *     runs: list<array{
     *         tool: array{
     *             driver: array{
     *                 name: string,
     *                 informationUri: string,
     *                 version?: string,
     *                 rules: list<array{id: string, shortDescription: array{text: string}}>
     *             }
     *         },
     *         results: list<array{
     *             ruleId: string,
     *             level: string,
     *             message: array{text: string},
     *             locations: list<array{
     *                 physicalLocation: array{
     *                     artifactLocation: array{uri: string},
     *                     region: array{startLine: int}
     *                 }
     *             }>,
     *             partialFingerprints: array{primaryLocationLineHash: string}
     *         }>
     *     }>
     * }
     */
    private function decodeSarif(string $json): array
    {
        /** @var array{
         *     '$schema': string,
         *     version: string,
         *     runs: list<array{
         *         tool: array{
         *             driver: array{
         *                 name: string,
         *                 informationUri: string,
         *                 version?: string,
         *                 rules: list<array{id: string, shortDescription: array{text: string}}>
         *             }
         *         },
         *         results: list<array{
         *             ruleId: string,
         *             level: string,
         *             message: array{text: string},
         *             locations: list<array{
         *                 physicalLocation: array{
         *                     artifactLocation: array{uri: string},
         *                     region: array{startLine: int}
         *                 }
         *             }>,
         *             partialFingerprints: array{primaryLocationLineHash: string}
         *         }>
         *     }>
         * } $decoded
         */
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

        return $decoded;
    }
}
