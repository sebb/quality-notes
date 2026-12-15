<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Command\Input;

use Symfony\Component\Console\Attribute\Option;

final readonly class GitNotesInput
{
    public function __construct(
        #[Option(description: 'Path to a quality-notes JSON configuration file')]
        public ?string $config = null,
        #[Option(description: 'Git notes ref namespace (e.g. "quality" for refs/notes/quality, default: "quality")')]
        public ?string $ref = null,
        #[Option(description: 'Git remote name for fetching and pushing notes (default: "origin")')]
        public ?string $remote = null,
        #[Option(description: 'Fetch existing quality notes from the remote before running')]
        public bool $fetch = true,
    ) {
    }
}
