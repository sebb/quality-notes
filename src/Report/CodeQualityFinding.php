<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Report;

final readonly class CodeQualityFinding
{
    public int $line;

    public function __construct(
        public string $description,
        public string $checkName,
        public string $fingerprint,
        public CodeQualitySeverity $severity,
        public string $path,
        int $line,
        public string $title = '',
        public CodeQualityFindingScope $scope = CodeQualityFindingScope::Hotspot,
        public ?string $itemKey = null,
    ) {
        $this->line = max(1, $line);
    }
}
