<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Diff;

use Closure;
use Sebb\QualityNotes\Complexity\ComplexitySummary;
use Sebb\QualityNotes\Coverage\CoverageSummary;
use Sebb\QualityNotes\Debt\DebtSummary;
use Sebb\QualityNotes\Git\BaselineResolutionStrategy;
use Sebb\QualityNotes\Git\GitNotesStorage;
use Sebb\QualityNotes\Git\ResolvedBaseline;
use Sebb\QualityNotes\Snapshot\MetricSection;
use Sebb\QualityNotes\Snapshot\QualitySnapshot;
use Sebb\QualityNotes\Types\TypeCoverageSummary;

final readonly class QualityComparator
{
    public function __construct(
        private CoverageDiffer $coverageDiffer,
        private ComplexityDiffer $complexityDiffer,
        private TypeCoverageDiffer $typeCoverageDiffer,
        private DebtDiffer $debtDiffer,
    ) {
    }

    public function compare(
        QualitySnapshot $snapshot,
        GitNotesStorage $storage,
        string $base,
        BaselineResolutionStrategy $strategy,
        string $ref,
    ): QualityDiff {
        $sectionCount = count(array_filter([
            $snapshot->coverage,
            $snapshot->complexity,
            $snapshot->types,
            $snapshot->debt,
        ], static fn (?object $section): bool => $section !== null));

        if ($sectionCount <= 1) {
            $resolveBaseline = static fn (MetricSection $section): ?ResolvedBaseline => $storage->resolveBaseline(
                $base,
                $strategy,
                $ref,
                requiredSection: $section,
            );
        } else {
            /** @var list<ResolvedBaseline> $resolvedBaselines */
            $resolvedBaselines = [];
            $knownUpTo = 0;
            $noBaselineFound = false;

            $resolveBaseline = function (MetricSection $section) use (
                $storage,
                $base,
                $strategy,
                $ref,
                &$resolvedBaselines,
                &$knownUpTo,
                &$noBaselineFound,
            ): ?ResolvedBaseline {
                return $this->resolveBaselineForSection(
                    $section,
                    $storage,
                    $base,
                    $strategy,
                    $ref,
                    $resolvedBaselines,
                    $knownUpTo,
                    $noBaselineFound,
                );
            };
        }

        return new QualityDiff(
            coverage: $this->compareSection(
                $snapshot->coverage,
                MetricSection::Coverage,
                $resolveBaseline,
                fn (CoverageSummary $current, ?QualitySnapshot $baseline, ?string $commitSha, int $behind): CoverageDiff => $this->coverageDiffer->diff(
                    current: $current,
                    baseline: $baseline?->coverage,
                    baselineCommit: $commitSha,
                    commitsBehindTarget: $behind,
                ),
            ),
            complexity: $this->compareSection(
                $snapshot->complexity,
                MetricSection::Complexity,
                $resolveBaseline,
                fn (ComplexitySummary $current, ?QualitySnapshot $baseline, ?string $commitSha, int $behind): ComplexityDiff => $this->complexityDiffer->diff(
                    current: $current,
                    baseline: $baseline?->complexity,
                    baselineCommit: $commitSha,
                    commitsBehindTarget: $behind,
                ),
            ),
            types: $this->compareSection(
                $snapshot->types,
                MetricSection::Types,
                $resolveBaseline,
                fn (TypeCoverageSummary $current, ?QualitySnapshot $baseline, ?string $commitSha, int $behind): TypeCoverageDiff => $this->typeCoverageDiffer->diff(
                    current: $current,
                    baseline: $baseline?->types,
                    baselineCommit: $commitSha,
                    commitsBehindTarget: $behind,
                ),
            ),
            debt: $this->compareSection(
                $snapshot->debt,
                MetricSection::Debt,
                $resolveBaseline,
                fn (DebtSummary $current, ?QualitySnapshot $baseline, ?string $commitSha, int $behind): DebtDiff => $this->debtDiffer->diff(
                    current: $current,
                    baseline: $baseline?->debt,
                    baselineCommit: $commitSha,
                    commitsBehindTarget: $behind,
                ),
            ),
            metadata: $snapshot->metadata,
        );
    }

    /**
     * @template TSummary of object
     * @template TDiff of object
     *
     * @param ?TSummary                                                $current
     * @param Closure(MetricSection): ?ResolvedBaseline                $resolveBaseline
     * @param Closure(TSummary, ?QualitySnapshot, ?string, int): TDiff $buildDiff
     *
     * @return ?TDiff
     */
    private function compareSection(
        ?object $current,
        MetricSection $section,
        Closure $resolveBaseline,
        Closure $buildDiff,
    ): ?object {
        if ($current === null) {
            return null;
        }

        $baseline = $resolveBaseline($section);

        return $buildDiff(
            $current,
            $baseline?->snapshot,
            $baseline?->commitSha,
            $baseline->commitsBehindTarget ?? 0,
        );
    }

    /**
     * @param list<ResolvedBaseline> $resolvedBaselines
     */
    private function resolveBaselineForSection(
        MetricSection $section,
        GitNotesStorage $storage,
        string $base,
        BaselineResolutionStrategy $strategy,
        string $ref,
        array &$resolvedBaselines,
        int &$knownUpTo,
        bool &$noBaselineFound,
    ): ?ResolvedBaseline {
        if ($noBaselineFound) {
            return null;
        }

        if ($resolvedBaselines === []) {
            $first = $storage->resolveBaseline($base, $strategy, $ref);
            if ($first === null) {
                $noBaselineFound = true;

                return null;
            }

            $resolvedBaselines[] = $first;
            $knownUpTo = $first->commitsBehindTarget;
        }

        foreach ($resolvedBaselines as $candidate) {
            if ($candidate->commitsBehindTarget <= $knownUpTo && $candidate->snapshot->hasSection($section)) {
                return $candidate;
            }
        }

        $resolved = $storage->resolveBaseline($base, $strategy, $ref, requiredSection: $section);
        if ($resolved !== null && $resolved->commitsBehindTarget === $knownUpTo + 1) {
            $resolvedBaselines[] = $resolved;
            $knownUpTo = $resolved->commitsBehindTarget;
        }

        return $resolved;
    }
}
