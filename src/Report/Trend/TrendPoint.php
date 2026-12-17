<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Report\Trend;

final readonly class TrendPoint
{
    public function __construct(
        public string $commitSha,
        public string $shortSha,
        public string $committedAt,
        public string $subject,
        public ?float $coveragePercentage,
        public ?float $maxCrap,
        public ?int $cognitiveMax,
        public ?float $cognitiveAvg,
        public ?int $cyclomaticMax,
        public ?float $cyclomaticAvg,
        public ?float $typeCoveragePercentage,
        public ?int $explicitMixed,
        public ?int $debtTotal,
    ) {
    }
}
