<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Ci;

use Sebb\QualityNotes\Git\GitAuthor;
use Sebb\QualityNotes\Git\GitRemoteAuth;
use SensitiveParameter;

final readonly class CiContext
{
    public function __construct(
        public CiProvider $provider,
        public string $baseBranch,
        public bool $isDefaultBranchPush,
        public ?string $pullRequestId = null,
        public ?string $apiBaseUrl = null,
        public ?string $repositoryId = null,
        #[SensitiveParameter]
        public ?string $commentToken = null,
        #[SensitiveParameter]
        public ?string $gitPushToken = null,
        public ?string $gitProjectUrl = null,
        public ?string $stepSummaryPath = null,
        public ?string $runUrl = null,
        public ?GitAuthor $fallbackAuthor = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'provider' => $this->provider,
            'baseBranch' => $this->baseBranch,
            'isDefaultBranchPush' => $this->isDefaultBranchPush,
            'pullRequestId' => $this->pullRequestId,
            'apiBaseUrl' => $this->apiBaseUrl,
            'repositoryId' => $this->repositoryId,
            'commentToken' => $this->commentToken === null ? null : ($this->commentToken !== '' ? '***' : ''),
            'gitPushToken' => $this->gitPushToken === null ? null : ($this->gitPushToken !== '' ? '***' : ''),
            'gitProjectUrl' => $this->gitProjectUrl,
            'stepSummaryPath' => $this->stepSummaryPath,
            'runUrl' => $this->runUrl,
            'fallbackAuthor' => $this->fallbackAuthor,
        ];
    }

    public function buildGitRemoteAuth(?string $existingRemoteUrl): ?GitRemoteAuth
    {
        return (new GitRemoteAuthFactory())->createFromCiContext($this, $existingRemoteUrl);
    }
}
