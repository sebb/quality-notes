<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Command\Input;

use Sebb\QualityNotes\Diff\QualityGates;
use Symfony\Component\Console\Attribute\Option;

final readonly class QualityGatesInput
{
    public function __construct(
        #[Option(description: 'Fail (exit code 1) if overall project coverage percentage is below this threshold')]
        public ?float $failUnder = null,
        #[Option(description: 'Fail (exit code 1) if overall coverage drops by more than this percentage compared to baseline')]
        public ?float $maxDrop = null,
        #[Option(description: 'Fail (exit code 1) if max cognitive complexity exceeds this threshold')]
        public ?int $maxCognitiveComplexity = null,
        #[Option(description: 'Fail (exit code 1) if max cognitive complexity increases by more than this amount compared to baseline')]
        public ?int $maxComplexityIncrease = null,
        #[Option(description: 'Fail (exit code 1) if max cyclomatic complexity exceeds this threshold')]
        public ?int $maxCyclomaticComplexity = null,
        #[Option(description: 'Fail (exit code 1) if max cyclomatic complexity increases by more than this amount compared to baseline')]
        public ?int $maxCyclomaticIncrease = null,
        #[Option(description: 'Fail (exit code 1) if overall type coverage percentage is below this threshold')]
        public ?float $minTypeCoverage = null,
        #[Option(description: 'Fail (exit code 1) if overall type coverage drops by more than this percentage compared to baseline')]
        public ?float $maxTypeCoverageDrop = null,
        #[Option(description: 'Fail (exit code 1) if explicit mixed type declarations exceed this threshold')]
        public ?int $maxMixedTypes = null,
        #[Option(description: 'Fail (exit code 1) if explicit mixed type declarations increase by more than this amount compared to baseline')]
        public ?int $maxMixedTypesIncrease = null,
        #[Option(description: 'Fail (exit code 1) if total baseline debt exceeds this threshold')]
        public ?int $maxDebt = null,
        #[Option(description: 'Fail (exit code 1) if total baseline debt increases by more than this amount compared to baseline')]
        public ?int $maxDebtIncrease = null,
        #[Option(description: 'Fail (exit code 1) if max CRAP index exceeds this threshold')]
        public ?float $maxCrap = null,
        #[Option(description: 'Fail (exit code 1) if max CRAP index increases by more than this amount compared to baseline')]
        public ?float $maxCrapIncrease = null,
        #[Option(description: 'Highlight newly added files with coverage below this percentage (default: 0, flags 0% files)')]
        public ?float $newFileCoverageThreshold = null,
    ) {
    }

    public function toQualityGates(): QualityGates
    {
        return new QualityGates(
            failUnder: $this->failUnder,
            maxDrop: $this->maxDrop,
            maxCrap: $this->maxCrap,
            maxCrapIncrease: $this->maxCrapIncrease,
            maxCognitiveComplexity: $this->maxCognitiveComplexity,
            maxComplexityIncrease: $this->maxComplexityIncrease,
            maxCyclomaticComplexity: $this->maxCyclomaticComplexity,
            maxCyclomaticIncrease: $this->maxCyclomaticIncrease,
            minTypeCoverage: $this->minTypeCoverage,
            maxTypeCoverageDrop: $this->maxTypeCoverageDrop,
            newFileCoverageThreshold: $this->newFileCoverageThreshold,
            maxMixedTypes: $this->maxMixedTypes,
            maxMixedTypesIncrease: $this->maxMixedTypesIncrease,
            maxDebt: $this->maxDebt,
            maxDebtIncrease: $this->maxDebtIncrease,
        );
    }
}
