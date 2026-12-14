<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Ci;

use Sebb\QualityNotes\Git\GitAuthor;
use Sebb\QualityNotes\Git\GitRemoteAuth;
use SensitiveParameter;
use SensitiveParameterValue;

final readonly class CiContext
{
    // Tokens live inside SensitiveParameterValue so that var_dump(), print_r(),
    // var_export() and json_encode() can never reveal them; read them through the getters.
    private ?SensitiveParameterValue $commentToken;
    private ?SensitiveParameterValue $gitPushToken;

    public function __construct(
        public CiProvider $provider,
        public string $baseBranch,
        public bool $isDefaultBranchPush,
        public ?string $pullRequestId = null,
        public ?string $apiBaseUrl = null,
        public ?string $repositoryId = null,
        #[SensitiveParameter]
        ?string $commentToken = null,
        #[SensitiveParameter]
        ?string $gitPushToken = null,
        public ?string $gitProjectUrl = null,
        public ?string $stepSummaryPath = null,
        public ?string $runUrl = null,
        public ?GitAuthor $fallbackAuthor = null,
    ) {
        $this->commentToken = $commentToken === null ? null : new SensitiveParameterValue($commentToken);
        $this->gitPushToken = $gitPushToken === null ? null : new SensitiveParameterValue($gitPushToken);
    }

    public function getCommentToken(): ?string
    {
        /** @var ?string $value */
        $value = $this->commentToken?->getValue();

        return $value;
    }

    public function getGitPushToken(): ?string
    {
        /** @var ?string $value */
        $value = $this->gitPushToken?->getValue();

        return $value;
    }

    public function buildGitRemoteAuth(?string $existingRemoteUrl): ?GitRemoteAuth
    {
        return (new GitRemoteAuthFactory())->createFromCiContext($this, $existingRemoteUrl);
    }
}
