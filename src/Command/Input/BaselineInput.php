<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Command\Input;

use Symfony\Component\Console\Attribute\Option;

final readonly class BaselineInput
{
    /**
     * @param list<string> $phpstanBaseline
     * @param list<string> $psalmBaseline
     * @param list<string> $deptracBaseline
     */
    public function __construct(
        #[Option(description: 'Path to a PHPStan baseline NEON file to track baseline debt (repeatable)')]
        public array $phpstanBaseline = [],
        #[Option(description: 'Path to a Psalm baseline XML file to track baseline debt (repeatable)')]
        public array $psalmBaseline = [],
        #[Option(description: 'Path to a Deptrac baseline YAML file to track baseline debt (repeatable)')]
        public array $deptracBaseline = [],
    ) {
    }

    /**
     * @return array<string, list<string>>
     */
    public function toBaselinesByTool(): array
    {
        return [
            'phpstan' => $this->phpstanBaseline,
            'psalm' => $this->psalmBaseline,
            'deptrac' => $this->deptracBaseline,
        ];
    }
}
