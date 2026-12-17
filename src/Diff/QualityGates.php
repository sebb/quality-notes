<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Diff;

use InvalidArgumentException;

final readonly class QualityGates
{
    public function __construct(
        public ?float $failUnder = null,
        public ?float $maxDrop = null,
        public ?float $maxCrap = null,
        public ?float $maxCrapIncrease = null,
        public ?int $maxCognitiveComplexity = null,
        public ?int $maxComplexityIncrease = null,
        public ?int $maxCyclomaticComplexity = null,
        public ?int $maxCyclomaticIncrease = null,
        public ?float $minTypeCoverage = null,
        public ?float $maxTypeCoverageDrop = null,
        public ?float $newFileCoverageThreshold = null,
        public ?int $maxMixedTypes = null,
        public ?int $maxMixedTypesIncrease = null,
        public ?int $maxDebt = null,
        public ?int $maxDebtIncrease = null,
    ) {
    }

    public function validate(bool $hasClover, bool $hasSource, bool $hasDebt = false): void
    {
        $this->validateOptionRanges();

        if (!$hasClover && $this->hasCoverageGate()) {
            throw new InvalidArgumentException('Coverage options (--fail-under, --max-drop, --max-crap, --max-crap-increase, --new-file-coverage-threshold) require --clover.');
        }

        if (!$hasSource && $this->hasSourceGate()) {
            throw new InvalidArgumentException('Complexity and type coverage quality gates (--max-cognitive-complexity, --max-complexity-increase, --max-cyclomatic-complexity, --max-cyclomatic-increase, --min-type-coverage, --max-type-coverage-drop, --max-mixed-types, --max-mixed-types-increase) require --source.');
        }

        if (!$hasDebt && $this->hasDebtGate()) {
            throw new InvalidArgumentException('Baseline debt quality gates (--max-debt, --max-debt-increase) require a baseline option (e.g. --phpstan-baseline, --psalm-baseline, or --deptrac-baseline).');
        }
    }

    private function validateOptionRanges(): void
    {
        $this->assertPercentageRange($this->failUnder, '--fail-under');
        $this->assertPercentageRange($this->maxDrop, '--max-drop');
        $this->assertPercentageRange($this->minTypeCoverage, '--min-type-coverage');
        $this->assertPercentageRange($this->maxTypeCoverageDrop, '--max-type-coverage-drop');
        $this->assertPercentageRange($this->newFileCoverageThreshold, '--new-file-coverage-threshold');

        $this->assertNonNegative($this->maxCrap, '--max-crap');
        $this->assertNonNegative($this->maxCrapIncrease, '--max-crap-increase');
        $this->assertNonNegative($this->maxCognitiveComplexity, '--max-cognitive-complexity');
        $this->assertNonNegative($this->maxComplexityIncrease, '--max-complexity-increase');
        $this->assertNonNegative($this->maxCyclomaticComplexity, '--max-cyclomatic-complexity');
        $this->assertNonNegative($this->maxCyclomaticIncrease, '--max-cyclomatic-increase');
        $this->assertNonNegative($this->maxMixedTypes, '--max-mixed-types');
        $this->assertNonNegative($this->maxMixedTypesIncrease, '--max-mixed-types-increase');
        $this->assertNonNegative($this->maxDebt, '--max-debt');
        $this->assertNonNegative($this->maxDebtIncrease, '--max-debt-increase');
    }

    private function assertPercentageRange(?float $value, string $option): void
    {
        if ($value !== null && (!is_finite($value) || $value < 0.0 || $value > 100.0)) {
            throw new InvalidArgumentException(sprintf('The %s option must be between 0 and 100.', $option));
        }
    }

    private function assertNonNegative(int|float|null $value, string $option): void
    {
        if ($value !== null && (!is_finite((float) $value) || $value < 0)) {
            throw new InvalidArgumentException(sprintf('The %s option must be greater than or equal to 0.', $option));
        }
    }

    private function hasCoverageGate(): bool
    {
        return $this->failUnder !== null
            || $this->maxDrop !== null
            || $this->maxCrap !== null
            || $this->maxCrapIncrease !== null
            || $this->newFileCoverageThreshold !== null;
    }

    private function hasSourceGate(): bool
    {
        return $this->maxCognitiveComplexity !== null
            || $this->maxComplexityIncrease !== null
            || $this->maxCyclomaticComplexity !== null
            || $this->maxCyclomaticIncrease !== null
            || $this->minTypeCoverage !== null
            || $this->maxTypeCoverageDrop !== null
            || $this->maxMixedTypes !== null
            || $this->maxMixedTypesIncrease !== null;
    }

    private function hasDebtGate(): bool
    {
        return $this->maxDebt !== null || $this->maxDebtIncrease !== null;
    }

    public function evaluate(QualityDiff $diff): ?string
    {
        return $this->evaluateAll($diff)[0] ?? null;
    }

    /**
     * @return list<string>
     */
    public function evaluateAll(QualityDiff $diff): array
    {
        $failures = [];

        if ($diff->coverage !== null) {
            array_push($failures, ...$this->evaluateCoverageGates($diff->coverage));
        }

        if ($diff->complexity !== null) {
            array_push($failures, ...$this->evaluateComplexityGates($diff->complexity));
        }

        if ($diff->types !== null) {
            array_push($failures, ...$this->evaluateTypeCoverageGates($diff->types));
        }

        if ($diff->debt !== null) {
            array_push($failures, ...$this->evaluateDebtGates($diff->debt));
        }

        return $failures;
    }

    public function effectiveNewFileCoverageThreshold(): float
    {
        return $this->newFileCoverageThreshold ?? 0.0;
    }

    /**
     * @return list<string>
     */
    public function warnings(QualityDiff $diff): array
    {
        $warnings = [];

        if ($diff->coverage !== null) {
            array_push($warnings, ...$this->collectCoverageWarnings($diff->coverage));
        }

        if ($diff->complexity !== null && $diff->complexity->baseline === null) {
            array_push($warnings, ...$this->collectComplexityWarnings());
        }

        if ($this->isMissingMixedBaseline($diff)) {
            $warnings[] = 'Skipping --max-mixed-types-increase because the baseline quality note predates mixed-type tracking.';
        }

        if ($this->isMissingDebtBaseline($diff)) {
            $warnings[] = 'Skipping --max-debt-increase because no comparable baseline debt note was found.';
        }

        return $warnings;
    }

    /**
     * @return list<string>
     */
    private function collectCoverageWarnings(CoverageDiff $coverage): array
    {
        $warnings = [];

        if ($coverage->current->project->maxCrap === null) {
            if ($this->maxCrap !== null) {
                $warnings[] = 'Skipping --max-crap because the Clover report does not include CRAP metrics.';
            }
            if ($this->maxCrapIncrease !== null) {
                $warnings[] = 'Skipping --max-crap-increase because the Clover report does not include CRAP metrics.';
            }

            return $warnings;
        }

        if ($this->maxCrapIncrease !== null && $coverage->projectMaxCrapDelta === null) {
            $warnings[] = $coverage->baseline === null
                ? 'Skipping --max-crap-increase because no comparable baseline coverage note was found.'
                : 'Skipping --max-crap-increase because the baseline quality note does not include CRAP metrics.';
        }

        return $warnings;
    }

    /**
     * @return list<string>
     */
    private function collectComplexityWarnings(): array
    {
        $warnings = [];

        if ($this->maxComplexityIncrease !== null) {
            $warnings[] = 'Skipping --max-complexity-increase because no comparable baseline complexity note was found.';
        }

        if ($this->maxCyclomaticIncrease !== null) {
            $warnings[] = 'Skipping --max-cyclomatic-increase because no comparable baseline complexity note was found.';
        }

        return $warnings;
    }

    public function isMissingMixedBaseline(QualityDiff $diff): bool
    {
        return $this->maxMixedTypesIncrease !== null
            && $diff->types?->baseline !== null
            && $diff->types->projectMixedDelta === null;
    }

    public function isMissingDebtBaseline(QualityDiff $diff): bool
    {
        return $this->maxDebtIncrease !== null
            && $diff->debt !== null
            && $diff->debt->projectDelta === null;
    }

    /**
     * @return list<string>
     */
    private function evaluateCoverageGates(CoverageDiff $diff): array
    {
        $project = $diff->current->project;
        $failures = $this->evaluatePercentageGates(
            'Coverage',
            $project->percentage,
            $diff->baseline?->project->percentage,
            $diff->projectPercentageDelta,
            $this->failUnder,
            $this->maxDrop,
        );

        if ($this->maxCrap !== null && $project->maxCrap !== null && $project->maxCrap > $this->maxCrap) {
            $failures[] = sprintf('Max CRAP index (%.2f) exceeds the maximum allowed threshold of %.2f.', $project->maxCrap, $this->maxCrap);
        }

        if ($this->maxCrapIncrease !== null && $diff->projectMaxCrapDelta !== null && $diff->projectMaxCrapDelta > $this->maxCrapIncrease) {
            $failures[] = sprintf(
                'Max CRAP index increased by %.2f (from %.2f to %.2f), which exceeds the maximum allowed increase of %.2f.',
                $diff->projectMaxCrapDelta,
                $diff->baseline?->project->maxCrap ?? 0.0,
                $project->maxCrap ?? 0.0,
                $this->maxCrapIncrease,
            );
        }

        return $failures;
    }

    /**
     * @return list<string>
     */
    private function evaluateComplexityGates(ComplexityDiff $diff): array
    {
        $currentCognitiveMax = $diff->current->project->cognitive->max;
        $currentCyclomaticMax = $diff->current->project->cyclomatic->max;
        $failures = [];

        if ($this->maxCognitiveComplexity !== null && $currentCognitiveMax > $this->maxCognitiveComplexity) {
            $failures[] = sprintf('Max cognitive complexity (%d) exceeds the maximum allowed threshold of %d.', $currentCognitiveMax, $this->maxCognitiveComplexity);
        }

        if ($this->maxComplexityIncrease !== null && $diff->cognitiveMaxDelta !== null && $diff->cognitiveMaxDelta > $this->maxComplexityIncrease) {
            $failures[] = sprintf(
                'Max cognitive complexity increased by %d (from %d to %d), which exceeds the maximum allowed increase of %d.',
                $diff->cognitiveMaxDelta,
                $diff->baseline?->project->cognitive->max ?? 0,
                $currentCognitiveMax,
                $this->maxComplexityIncrease,
            );
        }

        if ($this->maxCyclomaticComplexity !== null && $currentCyclomaticMax > $this->maxCyclomaticComplexity) {
            $failures[] = sprintf('Max cyclomatic complexity (%d) exceeds the maximum allowed threshold of %d.', $currentCyclomaticMax, $this->maxCyclomaticComplexity);
        }

        if ($this->maxCyclomaticIncrease !== null && $diff->cyclomaticMaxDelta !== null && $diff->cyclomaticMaxDelta > $this->maxCyclomaticIncrease) {
            $failures[] = sprintf(
                'Max cyclomatic complexity increased by %d (from %d to %d), which exceeds the maximum allowed increase of %d.',
                $diff->cyclomaticMaxDelta,
                $diff->baseline?->project->cyclomatic->max ?? 0,
                $currentCyclomaticMax,
                $this->maxCyclomaticIncrease,
            );
        }

        return $failures;
    }

    /**
     * @return list<string>
     */
    private function evaluateTypeCoverageGates(TypeCoverageDiff $diff): array
    {
        $project = $diff->current->project;
        $failures = $this->evaluatePercentageGates(
            'Type coverage',
            $project->percentage,
            $diff->baseline?->project->percentage,
            $diff->projectPercentageDelta,
            $this->minTypeCoverage,
            $this->maxTypeCoverageDrop,
        );

        if ($this->maxMixedTypes !== null && $project->mixed !== null && $project->mixed > $this->maxMixedTypes) {
            $failures[] = sprintf('Mixed type declarations (%d) exceed the maximum allowed threshold of %d.', $project->mixed, $this->maxMixedTypes);
        }

        if ($this->maxMixedTypesIncrease !== null && $diff->projectMixedDelta !== null && $diff->projectMixedDelta > $this->maxMixedTypesIncrease) {
            $failures[] = sprintf(
                'Mixed type declarations increased by %d (from %d to %d), which exceeds the maximum allowed increase of %d.',
                $diff->projectMixedDelta,
                $diff->baseline?->project->mixed ?? 0,
                $project->mixed ?? 0,
                $this->maxMixedTypesIncrease,
            );
        }

        return $failures;
    }

    /**
     * @return list<string>
     */
    private function evaluateDebtGates(DebtDiff $diff): array
    {
        $currentTotal = $diff->current->total;
        $failures = [];

        if ($this->maxDebt !== null && $currentTotal > $this->maxDebt) {
            $failures[] = sprintf('Baseline debt (%d) exceeds the maximum allowed threshold of %d.', $currentTotal, $this->maxDebt);
        }

        if ($this->maxDebtIncrease !== null && $diff->projectDelta !== null && $diff->projectDelta > $this->maxDebtIncrease) {
            $failures[] = sprintf(
                'Baseline debt increased by %d (from %d to %d), which exceeds the maximum allowed increase of %d.',
                $diff->projectDelta,
                $diff->baseline->total ?? 0,
                $currentTotal,
                $this->maxDebtIncrease,
            );
        }

        return $failures;
    }

    /**
     * @return list<string>
     */
    private function evaluatePercentageGates(
        string $metricLabel,
        float $currentPercentage,
        ?float $baselinePercentage,
        ?float $percentageDelta,
        ?float $minThreshold,
        ?float $maxDrop,
    ): array {
        $failures = [];

        if ($minThreshold !== null && $currentPercentage < $minThreshold) {
            $failures[] = sprintf('%s (%.2f%%) is below the required minimum threshold of %.2f%%.', $metricLabel, $currentPercentage, $minThreshold);
        }

        if ($maxDrop !== null && $percentageDelta !== null && $percentageDelta < -$maxDrop) {
            $failures[] = sprintf(
                '%s dropped by %.2f%% (from %.2f%% to %.2f%%), which exceeds the maximum allowed drop of %.2f%%.',
                $metricLabel,
                abs($percentageDelta),
                $baselinePercentage ?? 0.0,
                $currentPercentage,
                $maxDrop,
            );
        }

        return $failures;
    }
}
