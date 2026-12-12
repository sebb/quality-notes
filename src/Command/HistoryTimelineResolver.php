<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Command;

use Sebb\QualityNotes\Git\BaselineResolutionStrategy;
use Sebb\QualityNotes\Git\GitNotesStorage;
use Sebb\QualityNotes\Git\HistoryEntry;
use Sebb\QualityNotes\Snapshot\MetricSection;
use Sebb\QualityNotes\Snapshot\QualitySnapshot;

final readonly class HistoryTimelineResolver
{
    /**
     * @param list<HistoryEntry> $entries
     */
    public function resolve(array $entries, GitNotesStorage $storage, string $ref): HistoryTimeline
    {
        $entriesBySha = $this->indexEntriesBySha($entries);
        [$hasCoverage, $hasComplexity, $hasTypes, $hasDebt] = $this->detectVisibleSections($entries);

        /** @var array<string, ?QualitySnapshot> $externalBaselineCache */
        $externalBaselineCache = [];

        $rows = [];
        foreach ($entries as $entry) {
            $snapshot = $entry->snapshot;
            $rows[] = new HistoryTimelineEntry(
                entry: $entry,
                previousCoverage: $hasCoverage && $snapshot?->coverage !== null
                    ? $this->findPreviousSnapshot($entry, $entriesBySha, $storage, $ref, MetricSection::Coverage, $externalBaselineCache)?->coverage
                    : null,
                previousComplexity: $hasComplexity && $snapshot?->complexity !== null
                    ? $this->findPreviousSnapshot($entry, $entriesBySha, $storage, $ref, MetricSection::Complexity, $externalBaselineCache)?->complexity
                    : null,
                previousTypes: $hasTypes && $snapshot?->types !== null
                    ? $this->findPreviousSnapshot($entry, $entriesBySha, $storage, $ref, MetricSection::Types, $externalBaselineCache)?->types
                    : null,
                previousDebt: $hasDebt && $snapshot?->debt !== null
                    ? $this->findPreviousSnapshot($entry, $entriesBySha, $storage, $ref, MetricSection::Debt, $externalBaselineCache)?->debt
                    : null,
            );
        }

        return new HistoryTimeline(
            rows: $rows,
            hasCoverage: $hasCoverage,
            hasComplexity: $hasComplexity,
            hasTypes: $hasTypes,
            hasDebt: $hasDebt,
        );
    }

    /**
     * @param list<HistoryEntry> $entries
     *
     * @return array<string, HistoryEntry>
     */
    private function indexEntriesBySha(array $entries): array
    {
        $entriesBySha = [];
        foreach ($entries as $entry) {
            $entriesBySha[$entry->commitSha] = $entry;
        }

        return $entriesBySha;
    }

    /**
     * @param list<HistoryEntry> $entries
     *
     * @return array{bool, bool, bool, bool}
     */
    private function detectVisibleSections(array $entries): array
    {
        $hasCoverage = $this->hasSectionInEntries($entries, MetricSection::Coverage);
        $hasComplexity = $this->hasSectionInEntries($entries, MetricSection::Complexity);
        $hasTypes = $this->hasSectionInEntries($entries, MetricSection::Types);
        $hasDebt = $this->hasSectionInEntries($entries, MetricSection::Debt);

        if (!$hasCoverage && !$hasComplexity && !$hasTypes && !$hasDebt) {
            $hasCoverage = true;
        }

        return [$hasCoverage, $hasComplexity, $hasTypes, $hasDebt];
    }

    /**
     * @param list<HistoryEntry> $entries
     */
    private function hasSectionInEntries(array $entries, MetricSection $section): bool
    {
        return array_any(
            $entries,
            static fn (HistoryEntry $entry): bool => $entry->snapshot?->hasSection($section) ?? false,
        );
    }

    /**
     * @param array<string, HistoryEntry>     $entriesBySha
     * @param array<string, ?QualitySnapshot> $externalBaselineCache
     */
    private function findPreviousSnapshot(
        HistoryEntry $entry,
        array $entriesBySha,
        GitNotesStorage $storage,
        string $ref,
        MetricSection $section,
        array &$externalBaselineCache,
    ): ?QualitySnapshot {
        $cursor = $entry->firstParentSha;
        while ($cursor !== null && isset($entriesBySha[$cursor])) {
            $candidate = $entriesBySha[$cursor];
            if ($candidate->snapshot !== null && $candidate->snapshot->hasSection($section)) {
                return $candidate->snapshot;
            }

            $cursor = $candidate->firstParentSha;
        }

        if ($cursor !== null) {
            $cacheKey = $cursor . ':' . $section->value;
            if (!array_key_exists($cacheKey, $externalBaselineCache)) {
                $externalBaselineCache[$cacheKey] = $storage->resolveBaseline(
                    $cursor,
                    BaselineResolutionStrategy::Direct,
                    $ref,
                    GitNotesStorage::DEFAULT_MAX_WALK_BACK,
                    firstParentOnly: true,
                    requiredSection: $section,
                )?->snapshot;
            }

            return $externalBaselineCache[$cacheKey];
        }

        return null;
    }
}
