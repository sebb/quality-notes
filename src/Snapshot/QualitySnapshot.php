<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Snapshot;

use RuntimeException;
use Sebb\QualityNotes\Complexity\ComplexitySummary;
use Sebb\QualityNotes\Coverage\CoverageSummary;
use Sebb\QualityNotes\Debt\DebtSummary;
use Sebb\QualityNotes\Types\TypeCoverageSummary;
use Symfony\Component\Serializer\Attribute\Ignore;

final readonly class QualitySnapshot
{
    public const int CURRENT_VERSION = 1;

    /**
     * @param array<array-key, mixed> $extra Unknown top-level fields preserved for forward compatibility
     */
    public function __construct(
        public int $version = self::CURRENT_VERSION,
        public ?CoverageSummary $coverage = null,
        public ?ComplexitySummary $complexity = null,
        public ?TypeCoverageSummary $types = null,
        public ?DebtSummary $debt = null,
        #[Ignore]
        public array $extra = [],
        #[Ignore]
        public SourceMetadata $metadata = new SourceMetadata(),
    ) {
    }

    public function hasSection(MetricSection $section): bool
    {
        return match ($section) {
            MetricSection::Coverage => $this->coverage !== null,
            MetricSection::Complexity => $this->complexity !== null,
            MetricSection::Types => $this->types !== null,
            MetricSection::Debt => $this->debt !== null,
        };
    }

    #[Ignore]
    public function isEmpty(): bool
    {
        return $this->version <= self::CURRENT_VERSION
            && $this->coverage === null
            && $this->complexity === null
            && $this->types === null
            && $this->debt === null
            && $this->extra === [];
    }

    #[Ignore]
    public function formatSummary(): string
    {
        $details = [];

        if ($this->coverage !== null) {
            $project = $this->coverage->project;
            $details[] = sprintf('coverage %.2f%% (%d/%d statements)', $project->percentage, $project->covered, $project->statements);
        }

        if ($this->complexity !== null) {
            $details[] = sprintf(
                'cognitive max %d / avg %.2f',
                $this->complexity->project->cognitive->max,
                $this->complexity->project->cognitive->avg,
            );
        }

        if ($this->types !== null) {
            $mixedSuffix = ($this->types->project->mixed ?? 0) > 0
                ? sprintf(', %d mixed', $this->types->project->mixed)
                : '';
            $details[] = sprintf(
                'types %.2f%% (%d/%d%s)',
                $this->types->project->percentage,
                $this->types->project->typed,
                $this->types->project->total,
                $mixedSuffix,
            );
        }

        if ($this->debt !== null) {
            $details[] = $this->formatDebtSummary($this->debt);
        }

        return implode('; ', $details);
    }

    public function merge(self $incoming): self
    {
        $this->assertMergeable($incoming);

        return new self(
            version: max($this->version, $incoming->version),
            coverage: $incoming->coverage ?? $this->coverage,
            complexity: $incoming->complexity ?? $this->complexity,
            types: $incoming->types ?? $this->types,
            debt: $this->mergeDebt($incoming->debt),
            extra: array_replace($this->extra, $incoming->extra),
            metadata: $this->mergeMetadata($incoming),
        );
    }

    private function assertMergeable(self $incoming): void
    {
        $minVersion = 1;
        $maxVersion = self::CURRENT_VERSION;
        $valid = $this->version >= $minVersion
            && $this->version <= $maxVersion
            && $incoming->version >= $minVersion
            && $incoming->version <= $maxVersion;

        if (!$valid) {
            throw new RuntimeException(sprintf('Cannot merge quality note with unsupported schema version (existing: %d, incoming: %d, supported: 1..%d).', $this->version, $incoming->version, self::CURRENT_VERSION));
        }
    }

    private function mergeDebt(?DebtSummary $incoming): ?DebtSummary
    {
        if ($this->debt === null || $incoming === null) {
            return $incoming ?? $this->debt;
        }

        return $this->debt->merge($incoming);
    }

    private function mergeMetadata(self $incoming): SourceMetadata
    {
        $preferIncomingLocations = $incoming->complexity !== null
            || ($incoming->coverage !== null && $this->complexity === null);
        $itemLocations = $preferIncomingLocations
            ? $incoming->metadata->itemLocations + $this->metadata->itemLocations
            : $this->metadata->itemLocations + $incoming->metadata->itemLocations;

        $cognitiveHotspots = $incoming->complexity !== null
            ? $incoming->metadata->cognitiveHotspots
            : [...$this->metadata->cognitiveHotspots, ...$incoming->metadata->cognitiveHotspots];

        $crapHotspots = $incoming->coverage !== null
            ? $incoming->metadata->crapHotspots
            : [...$this->metadata->crapHotspots, ...$incoming->metadata->crapHotspots];

        return new SourceMetadata(
            itemLocations: $itemLocations,
            cognitiveHotspots: $cognitiveHotspots,
            crapHotspots: $crapHotspots,
        );
    }

    private function formatDebtSummary(DebtSummary $debt): string
    {
        if ($debt->tools === []) {
            return sprintf('debt %d', $debt->total);
        }

        $toolParts = [];
        foreach ($debt->tools as $tool => $summary) {
            $toolParts[] = sprintf('%s: %d', $tool, $summary->total);
        }

        return sprintf('debt %d (%s)', $debt->total, implode(', ', $toolParts));
    }
}
