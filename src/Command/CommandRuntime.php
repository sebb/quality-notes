<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Command;

use Sebb\QualityNotes\Config\ProjectConfig;
use Sebb\QualityNotes\Git\GitNotesStorage;

final readonly class CommandRuntime
{
    public function __construct(
        public ?string $workspace,
        public GitNotesStorage $storage,
        public ProjectConfig $config,
        public string $ref,
        public string $remote,
        public ?string $repositoryRoot = null,
    ) {
    }
}
