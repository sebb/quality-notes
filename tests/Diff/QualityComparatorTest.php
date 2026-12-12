<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Diff;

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
use Sebb\QualityNotes\Diff\QualityComparator;
use Sebb\QualityNotes\Diff\TypeCoverageDiffer;
use Sebb\QualityNotes\Git\BaselineResolutionStrategy;
use Sebb\QualityNotes\Git\GitNotesStorage;
use Sebb\QualityNotes\Serializer\QualitySerializer;
use Sebb\QualityNotes\Snapshot\QualitySnapshot;
use Sebb\QualityNotes\Tests\Support\GitRepository;
use Sebb\QualityNotes\Types\TypeBucket;
use Sebb\QualityNotes\Types\TypeCoverageMetrics;
use Sebb\QualityNotes\Types\TypeCoverageSummary;

final class QualityComparatorTest extends TestCase
{
    private ?GitRepository $repo = null;

    protected function tearDown(): void
    {
        $this->repo?->cleanup();
        $this->repo = null;
    }

    public function testFullBaselineAtTargetCommitPopulatesAllSections(): void
    {
        $repo = $this->createRepo();
        $storage = new GitNotesStorage(QualitySerializer::createDefault(), $repo->repoDir);

        $c0 = $this->commitFile($repo, 'a.txt', "c0\n", 'C0');
        $storage->recordNote($this->fullSnapshot(covered: 80, cognitiveMax: 5, typed: 70, debt: 4), $c0);
        $this->commitFile($repo, 'b.txt', "head\n", 'HEAD');

        $current = $this->fullSnapshot(covered: 85, cognitiveMax: 7, typed: 75, debt: 2);
        $diff = $this->createComparator()->compare($current, $storage, $c0, BaselineResolutionStrategy::Direct, GitNotesStorage::DEFAULT_NOTES_REF);

        self::assertNotNull($diff->coverage);
        self::assertSame($c0, $diff->coverage->baselineCommit);
        self::assertSame(0, $diff->coverage->commitsBehindTarget);
        self::assertSame(5.0, $diff->coverage->projectPercentageDelta);

        self::assertNotNull($diff->complexity);
        self::assertSame($c0, $diff->complexity->baselineCommit);
        self::assertSame(0, $diff->complexity->commitsBehindTarget);
        self::assertSame(2, $diff->complexity->cognitiveMaxDelta);

        self::assertNotNull($diff->types);
        self::assertSame($c0, $diff->types->baselineCommit);
        self::assertSame(0, $diff->types->commitsBehindTarget);
        self::assertSame(5.0, $diff->types->projectPercentageDelta);

        self::assertNotNull($diff->debt);
        self::assertSame($c0, $diff->debt->baselineCommit);
        self::assertSame(0, $diff->debt->commitsBehindTarget);
        self::assertSame(-2, $diff->debt->projectDelta);
    }

    public function testFullBaselineWalkedBackBehindTargetReusesSingleCommit(): void
    {
        $repo = $this->createRepo();
        $storage = new GitNotesStorage(QualitySerializer::createDefault(), $repo->repoDir);

        $c1 = $this->commitFile($repo, 'a.txt', "c1\n", 'C1');
        $storage->recordNote($this->fullSnapshot(covered: 70, cognitiveMax: 4, typed: 60, debt: 6), $c1);

        $c0 = $this->commitFile($repo, 'b.txt', "c0\n", 'C0 (no note)');
        $this->commitFile($repo, 'c.txt', "head\n", 'HEAD');

        $current = $this->fullSnapshot(covered: 80, cognitiveMax: 6, typed: 80, debt: 3);
        $diff = $this->createComparator()->compare($current, $storage, $c0, BaselineResolutionStrategy::Direct, GitNotesStorage::DEFAULT_NOTES_REF);

        self::assertNotNull($diff->coverage);
        self::assertSame($c1, $diff->coverage->baselineCommit);
        self::assertSame(1, $diff->coverage->commitsBehindTarget);

        self::assertNotNull($diff->complexity);
        self::assertSame($c1, $diff->complexity->baselineCommit);
        self::assertSame(1, $diff->complexity->commitsBehindTarget);

        self::assertNotNull($diff->types);
        self::assertSame($c1, $diff->types->baselineCommit);
        self::assertSame(1, $diff->types->commitsBehindTarget);

        self::assertNotNull($diff->debt);
        self::assertSame($c1, $diff->debt->baselineCommit);
        self::assertSame(1, $diff->debt->commitsBehindTarget);
    }

    public function testSplitNotesCaseADoesNotShadowCloserTypesNote(): void
    {
        $repo = $this->createRepo();
        $storage = new GitNotesStorage(QualitySerializer::createDefault(), $repo->repoDir);

        $c1 = $this->commitFile($repo, 'a.txt', "c1\n", 'C1');
        $storage->recordNote(new QualitySnapshot(
            coverage: $this->coverageSummary(75),
            types: $this->typeSummary(60),
        ), $c1);

        $c0 = $this->commitFile($repo, 'b.txt', "c0\n", 'C0');
        $storage->recordNote(new QualitySnapshot(
            types: $this->typeSummary(70),
        ), $c0);

        $this->commitFile($repo, 'c.txt', "head\n", 'HEAD');

        $current = new QualitySnapshot(
            coverage: $this->coverageSummary(85),
            types: $this->typeSummary(80),
        );
        $diff = $this->createComparator()->compare($current, $storage, $c0, BaselineResolutionStrategy::Direct, GitNotesStorage::DEFAULT_NOTES_REF);

        self::assertNotNull($diff->coverage);
        self::assertSame($c1, $diff->coverage->baselineCommit);
        self::assertSame(1, $diff->coverage->commitsBehindTarget);
        self::assertSame(10.0, $diff->coverage->projectPercentageDelta);

        self::assertNotNull($diff->types);
        self::assertSame($c0, $diff->types->baselineCommit);
        self::assertSame(0, $diff->types->commitsBehindTarget);
        self::assertSame(10.0, $diff->types->projectPercentageDelta);

        self::assertNull($diff->complexity);
        self::assertNull($diff->debt);
    }

    public function testSplitNotesCaseBDoesNotSkipIntermediateTypesNote(): void
    {
        $repo = $this->createRepo();
        $storage = new GitNotesStorage(QualitySerializer::createDefault(), $repo->repoDir);

        $c2 = $this->commitFile($repo, 'a.txt', "c2\n", 'C2');
        $storage->recordNote(new QualitySnapshot(
            complexity: $this->complexitySummary(12),
            types: $this->typeSummary(50),
        ), $c2);

        $c1 = $this->commitFile($repo, 'b.txt', "c1\n", 'C1');
        $storage->recordNote(new QualitySnapshot(
            types: $this->typeSummary(70),
        ), $c1);

        $c0 = $this->commitFile($repo, 'c.txt', "c0\n", 'C0');
        $storage->recordNote(new QualitySnapshot(
            coverage: $this->coverageSummary(65),
        ), $c0);

        $this->commitFile($repo, 'd.txt', "head\n", 'HEAD');

        $current = new QualitySnapshot(
            coverage: $this->coverageSummary(80),
            complexity: $this->complexitySummary(15),
            types: $this->typeSummary(85),
        );
        $diff = $this->createComparator()->compare($current, $storage, $c0, BaselineResolutionStrategy::Direct, GitNotesStorage::DEFAULT_NOTES_REF);

        self::assertNotNull($diff->coverage);
        self::assertSame($c0, $diff->coverage->baselineCommit);
        self::assertSame(0, $diff->coverage->commitsBehindTarget);

        self::assertNotNull($diff->complexity);
        self::assertSame($c2, $diff->complexity->baselineCommit);
        self::assertSame(2, $diff->complexity->commitsBehindTarget);

        self::assertNotNull($diff->types);
        self::assertSame($c1, $diff->types->baselineCommit);
        self::assertSame(1, $diff->types->commitsBehindTarget);
        self::assertSame(15.0, $diff->types->projectPercentageDelta);

        self::assertNull($diff->debt);
    }

    public function testSingleSectionMissingBaselineAndEmptySnapshotHandling(): void
    {
        $repo = $this->createRepo();
        $storage = new GitNotesStorage(QualitySerializer::createDefault(), $repo->repoDir);

        $c1 = $this->commitFile($repo, 'a.txt', "c1\n", 'C1');
        $storage->recordNote(new QualitySnapshot(
            coverage: $this->coverageSummary(75),
        ), $c1);

        $c0 = $this->commitFile($repo, 'b.txt', "c0\n", 'C0');
        $storage->recordNote(new QualitySnapshot(
            types: $this->typeSummary(65),
        ), $c0);

        $this->commitFile($repo, 'c.txt', "head\n", 'HEAD');

        // Single section resolves directly to C1 where coverage exists
        $singleSection = new QualitySnapshot(coverage: $this->coverageSummary(85));
        $singleDiff = $this->createComparator()->compare($singleSection, $storage, $c0, BaselineResolutionStrategy::Direct, GitNotesStorage::DEFAULT_NOTES_REF);
        self::assertNotNull($singleDiff->coverage);
        self::assertSame($c1, $singleDiff->coverage->baselineCommit);
        self::assertSame(1, $singleDiff->coverage->commitsBehindTarget);
        self::assertNull($singleDiff->complexity);
        self::assertNull($singleDiff->types);
        self::assertNull($singleDiff->debt);

        // Missing baseline note anywhere produces null baselines without errors
        $noNotesRepo = $this->createRepo();
        $noNotesStorage = new GitNotesStorage(QualitySerializer::createDefault(), $noNotesRepo->repoDir);
        $baseCommit = $this->commitFile($noNotesRepo, 'init.txt', "init\n", 'Init');
        $this->commitFile($noNotesRepo, 'next.txt', "next\n", 'Next');

        $fullCurrent = $this->fullSnapshot(covered: 80, cognitiveMax: 5, typed: 75, debt: 2);
        $noBaseDiff = $this->createComparator()->compare($fullCurrent, $noNotesStorage, $baseCommit, BaselineResolutionStrategy::Direct, GitNotesStorage::DEFAULT_NOTES_REF);

        self::assertNotNull($noBaseDiff->coverage);
        self::assertNull($noBaseDiff->coverage->baseline);
        self::assertNull($noBaseDiff->coverage->baselineCommit);
        self::assertNotNull($noBaseDiff->complexity);
        self::assertNull($noBaseDiff->complexity->baseline);
        self::assertNotNull($noBaseDiff->types);
        self::assertNull($noBaseDiff->types->baseline);
        self::assertNotNull($noBaseDiff->debt);
        self::assertNull($noBaseDiff->debt->baseline);

        // Empty snapshot produces all-null QualityDiff
        $emptyDiff = $this->createComparator()->compare(new QualitySnapshot(), $storage, $c0, BaselineResolutionStrategy::Direct, GitNotesStorage::DEFAULT_NOTES_REF);
        self::assertNull($emptyDiff->coverage);
        self::assertNull($emptyDiff->complexity);
        self::assertNull($emptyDiff->types);
        self::assertNull($emptyDiff->debt);
    }

    public function testMergeBaseStrategyWithSplitNotesAndGapCommitsResolvesEachSectionAccurately(): void
    {
        $repo = $this->createRepo();
        $storage = new GitNotesStorage(QualitySerializer::createDefault(), $repo->repoDir);

        $c2 = $this->commitFile($repo, 'a.txt', "c2\n", 'C2');
        $storage->recordNote(new QualitySnapshot(
            complexity: $this->complexitySummary(12),
            types: $this->typeSummary(55),
        ), $c2);

        $this->commitFile($repo, 'b.txt', "c1-gap\n", 'C1 (no note)');

        $c0 = $this->commitFile($repo, 'c.txt', "c0\n", 'C0 (merge base)');
        $storage->recordNote(new QualitySnapshot(
            coverage: $this->coverageSummary(70),
        ), $c0);

        $mainBranch = trim($repo->runGit(['rev-parse', '--abbrev-ref', 'HEAD']));

        // Feature branch off C0
        $repo->runGit(['checkout', '-b', 'feat/branch']);
        $this->commitFile($repo, 'feat.txt', "feat\n", 'Feature commit');

        // Advance main branch with a newer note that should NOT be chosen by MergeBase
        $repo->runGit(['checkout', $mainBranch]);
        $mainTip = $this->commitFile($repo, 'main-tip.txt', "main-tip\n", 'Main tip');
        $storage->recordNote($this->fullSnapshot(covered: 99, cognitiveMax: 1, typed: 99, debt: 0), $mainTip);

        $repo->runGit(['checkout', 'feat/branch']);

        $current = new QualitySnapshot(
            coverage: $this->coverageSummary(85),
            complexity: $this->complexitySummary(15),
            types: $this->typeSummary(80),
        );
        $diff = $this->createComparator()->compare($current, $storage, $mainBranch, BaselineResolutionStrategy::MergeBase, GitNotesStorage::DEFAULT_NOTES_REF);

        self::assertNotNull($diff->coverage);
        self::assertSame($c0, $diff->coverage->baselineCommit);
        self::assertSame(0, $diff->coverage->commitsBehindTarget);
        self::assertSame(15.0, $diff->coverage->projectPercentageDelta);

        self::assertNotNull($diff->complexity);
        self::assertSame($c2, $diff->complexity->baselineCommit);
        self::assertSame(2, $diff->complexity->commitsBehindTarget);
        self::assertSame(3, $diff->complexity->cognitiveMaxDelta);

        self::assertNotNull($diff->types);
        self::assertSame($c2, $diff->types->baselineCommit);
        self::assertSame(2, $diff->types->commitsBehindTarget);
        self::assertSame(25.0, $diff->types->projectPercentageDelta);

        self::assertNull($diff->debt);
    }

    private function createComparator(): QualityComparator
    {
        return new QualityComparator(
            new CoverageDiffer(),
            new ComplexityDiffer(),
            new TypeCoverageDiffer(),
            new DebtDiffer(),
        );
    }

    private function createRepo(): GitRepository
    {
        $this->repo?->cleanup();
        $this->repo = GitRepository::create('quality-comparator-test');

        return $this->repo;
    }

    private function commitFile(GitRepository $repo, string $path, string $content, string $message): string
    {
        file_put_contents($repo->repoDir . '/' . $path, $content);
        $repo->runGit(['add', $path]);
        $repo->runGit(['commit', '-m', $message]);

        return $repo->runGit(['rev-parse', 'HEAD']);
    }

    private function fullSnapshot(int $covered, int $cognitiveMax, int $typed, int $debt): QualitySnapshot
    {
        return new QualitySnapshot(
            coverage: $this->coverageSummary($covered),
            complexity: $this->complexitySummary($cognitiveMax),
            types: $this->typeSummary($typed),
            debt: $this->debtSummary($debt),
        );
    }

    private function coverageSummary(int $covered): CoverageSummary
    {
        return new CoverageSummary(
            project: new ItemMetrics(statements: 100, covered: $covered),
        );
    }

    private function complexitySummary(int $cognitiveMax): ComplexitySummary
    {
        return new ComplexitySummary(
            project: new ComplexityProjectMetrics(
                files: 1,
                classes: 1,
                methods: 1,
                ncloc: 10,
                cyclomatic: new ComplexityDistribution(total: 2, avg: 2.0, max: 2),
                cognitive: new ComplexityDistribution(total: $cognitiveMax, avg: (float) $cognitiveMax, max: $cognitiveMax, hotspots: 0),
            ),
        );
    }

    private function typeSummary(int $typed): TypeCoverageSummary
    {
        return new TypeCoverageSummary(
            project: new TypeCoverageMetrics(
                typed: $typed,
                total: 100,
                params: new TypeBucket($typed, 100, mixed: 0),
                returns: new TypeBucket(0, 0, mixed: 0),
                properties: new TypeBucket(0, 0, mixed: 0),
                constants: new TypeBucket(0, 0, mixed: 0),
                mixed: 0,
            ),
        );
    }

    private function debtSummary(int $total): DebtSummary
    {
        return new DebtSummary(tools: [
            'phpstan' => new ToolDebtSummary(total: $total),
        ]);
    }
}
