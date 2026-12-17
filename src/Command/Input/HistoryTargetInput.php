<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Command\Input;

use Sebb\QualityNotes\Command\HistoryTarget;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\Option;

final readonly class HistoryTargetInput
{
    public function __construct(
        #[Argument(description: 'Git commit reference or double-/triple-dot range to inspect (e.g. "v0.1.0..v0.2.0", "main..HEAD", "main...feature")')]
        public ?string $range = null,
        #[Option(description: 'Maximum number of commits to inspect (defaults to 10 unless a double-/triple-dot range is given)', shortcut: 'l')]
        public ?int $limit = null,
        #[Option(description: 'Branch or commit reference to inspect (defaults to "HEAD"; cannot be combined with the range argument)', shortcut: 'b')]
        public ?string $branch = null,
    ) {
    }

    public function toHistoryTarget(int $defaultLimit = HistoryTarget::DEFAULT_LIMIT): HistoryTarget
    {
        return HistoryTarget::resolve($this->range, $this->branch, $this->limit, $defaultLimit);
    }
}
