<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Command;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Sebb\QualityNotes\Command\BackfillTargetSelector;
use Sebb\QualityNotes\Complexity\ComplexityDistribution;
use Sebb\QualityNotes\Complexity\ComplexityProjectMetrics;
use Sebb\QualityNotes\Complexity\ComplexitySummary;
use Sebb\QualityNotes\Coverage\CoverageSummary;
use Sebb\QualityNotes\Coverage\ItemMetrics;
use Sebb\QualityNotes\Debt\DebtSummary;
use Sebb\QualityNotes\Debt\ToolDebtSummary;
use Sebb\QualityNotes\Git\HistoryEntry;
use Sebb\QualityNotes\Snapshot\QualitySnapshot;
use Sebb\QualityNotes\Types\TypeBucket;
use Sebb\QualityNotes\Types\TypeCoverageMetrics;
use Sebb\QualityNotes\Types\TypeCoverageSummary;

final class BackfillTargetSelectorTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/quality-notes-selector-' . bin2hex(random_bytes(6));
        mkdir($this->tempDir . '/src/Sub', 0777, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tempDir . '/src/Sub')) {
            rmdir($this->tempDir . '/src/Sub');
        }
        if (is_dir($this->tempDir . '/src')) {
            rmdir($this->tempDir . '/src');
        }
        if (is_dir($this->tempDir)) {
            rmdir($this->tempDir);
        }
    }

    public function testSelectTargetsReversesToOldestFirstAndChecksMissingSections(): void
    {
        $selector = new BackfillTargetSelector();

        $completeSnapshot = new QualitySnapshot(
            coverage: new CoverageSummary(new ItemMetrics(10, 8)),
            complexity: new ComplexitySummary(new ComplexityProjectMetrics(
                1,
                1,
                1,
                10,
                new ComplexityDistribution(1, 1.0, 1),
                new ComplexityDistribution(1, 1.0, 1),
            )),
            types: new TypeCoverageSummary(new TypeCoverageMetrics(
                1,
                1,
                new TypeBucket(1, 1),
                new TypeBucket(0, 0),
                new TypeBucket(0, 0),
                new TypeBucket(0, 0),
            )),
            debt: new DebtSummary(tools: ['phpstan' => new ToolDebtSummary(total: 2)]),
        );

        $covOnlySnapshot = new QualitySnapshot(
            coverage: new CoverageSummary(new ItemMetrics(10, 8)),
        );

        $complexityOnlySnapshot = new QualitySnapshot(
            complexity: $completeSnapshot->complexity,
        );

        $newestComplete = new HistoryEntry('sha4', 'sha4', 'Complete', '2026-01-04', $completeSnapshot);
        $missingDebt = new HistoryEntry('sha3', 'sha3', 'Cov only', '2026-01-03', $covOnlySnapshot);
        $missingTypes = new HistoryEntry('sha2', 'sha2', 'Complexity only', '2026-01-02', $complexityOnlySnapshot);
        $oldestNoNote = new HistoryEntry('sha1', 'sha1', 'No note', '2026-01-01', null);

        $entries = [$newestComplete, $missingDebt, $missingTypes, $oldestNoNote];

        // Coverage only: skips sha4 and sha3, selects sha1 then sha2
        $covTargets = $selector->selectTargets($entries, force: false, runCoverage: true, runAst: false, requestedDebtTools: []);
        self::assertSame(['sha1', 'sha2'], array_map(static fn (HistoryEntry $e): string => $e->commitSha, $covTargets));

        // AST requires both complexity and types: sha2 has complexity but lacks types -> selected
        $astTargets = $selector->selectTargets($entries, force: false, runCoverage: false, runAst: true, requestedDebtTools: []);
        self::assertSame(['sha1', 'sha2', 'sha3'], array_map(static fn (HistoryEntry $e): string => $e->commitSha, $astTargets));

        // Requested debt tool phpstan: sha4 has phpstan, others do not
        $debtTargets = $selector->selectTargets($entries, force: false, runCoverage: false, runAst: false, requestedDebtTools: ['phpstan']);
        self::assertSame(['sha1', 'sha2', 'sha3'], array_map(static fn (HistoryEntry $e): string => $e->commitSha, $debtTargets));

        // Requested debt tool psalm: sha4 lacks psalm so all 4 are selected oldest-first
        $psalmTargets = $selector->selectTargets($entries, force: false, runCoverage: false, runAst: false, requestedDebtTools: ['psalm']);
        self::assertSame(['sha1', 'sha2', 'sha3', 'sha4'], array_map(static fn (HistoryEntry $e): string => $e->commitSha, $psalmTargets));

        // Force returns all entries oldest-first
        $forced = $selector->selectTargets($entries, force: true, runCoverage: true, runAst: false, requestedDebtTools: []);
        self::assertSame(['sha1', 'sha2', 'sha3', 'sha4'], array_map(static fn (HistoryEntry $e): string => $e->commitSha, $forced));
    }

    public function testNormalizeSourcePathsAndBaselinesByToolUsingPathHelper(): void
    {
        $selector = new BackfillTargetSelector();

        $normalized = $selector->normalizeSourcePaths([
            '.',
            './',
            'src/./Sub/../Sub',
            $this->tempDir,
            $this->tempDir . '/src/Sub',
            $this->tempDir . '/nonexistent/nested/../file.php',
        ], $this->tempDir);

        self::assertSame([
            '.',
            '.',
            'src/Sub',
            '.',
            'src/Sub',
            'nonexistent/file.php',
        ], $normalized);

        $normalizedBaselines = $selector->normalizeBaselinesByTool([
            'phpstan' => [$this->tempDir . '/phpstan.neon', './build/../phpstan-extra.neon'],
            'psalm' => ['psalm.xml'],
        ], $this->tempDir);

        self::assertSame([
            'phpstan' => ['phpstan.neon', 'phpstan-extra.neon'],
            'psalm' => ['psalm.xml'],
        ], $normalizedBaselines);
    }

    public function testNormalizeRejectsAbsolutePathOutsideRepositoryRoot(): void
    {
        $selector = new BackfillTargetSelector();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must be inside the repository root');

        $selector->normalizeSourcePaths(['/outside/repo/src'], $this->tempDir);
    }

    public function testNormalizeRejectsRelativeTraversalOutsideRepositoryRoot(): void
    {
        $selector = new BackfillTargetSelector();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('cannot traverse outside the repository root');

        $selector->normalizeSourcePaths(['src/../../escape'], $this->tempDir);
    }

    public function testNormalizeHandlesSymlinkedRootAndRejectsSiblingPrefixAndDirectParentTraversal(): void
    {
        $symlinkRoot = $this->tempDir . '-link';
        $siblingDir = $this->tempDir . '-sibling';
        mkdir($siblingDir, 0777, true);
        symlink($this->tempDir, $symlinkRoot);

        try {
            $selector = new BackfillTargetSelector();

            self::assertSame(
                ['.', 'src/Sub', '.'],
                $selector->normalizeSourcePaths([
                    $this->tempDir,
                    $this->tempDir . '/src/Sub',
                    $symlinkRoot,
                ], $symlinkRoot),
            );
            self::assertSame(
                ['.', 'src/Sub'],
                $selector->normalizeSourcePaths([
                    $symlinkRoot,
                    $symlinkRoot . '/src/Sub',
                ], $this->tempDir),
            );

            foreach ([$siblingDir . '/File.php', '../outside'] as $invalidPath) {
                try {
                    $selector->normalizeSourcePaths([$invalidPath], $symlinkRoot);
                    self::fail(sprintf('Expected InvalidArgumentException for "%s".', $invalidPath));
                } catch (InvalidArgumentException) {
                    $this->addToAssertionCount(1);
                }
            }
        } finally {
            if (is_link($symlinkRoot)) {
                unlink($symlinkRoot);
            }
            if (is_dir($siblingDir)) {
                rmdir($siblingDir);
            }
        }
    }
}
