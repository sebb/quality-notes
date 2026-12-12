<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Git;

use SensitiveParameter;

final readonly class GitRemoteAuth
{
    public function __construct(
        public string $remoteUrl,
        #[SensitiveParameter]
        public string $authorizationHeader,
        #[SensitiveParameter]
        public string $secretToRedact,
    ) {
    }

    /**
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return [
            'remoteUrl' => $this->remoteUrl,
            'authorizationHeader' => $this->authorizationHeader !== '' ? '***' : '',
            'secretToRedact' => $this->secretToRedact !== '' ? '***' : '',
        ];
    }

    /**
     * @param ?array<string, string> $baseEnv
     *
     * @return array<string, string>
     */
    public function toGitEnv(?array $baseEnv = null): array
    {
        $rawCount = null;
        if ($baseEnv !== null) {
            $rawCount = $baseEnv['GIT_CONFIG_COUNT'] ?? null;
        } else {
            $envValue = getenv('GIT_CONFIG_COUNT');
            if ($envValue !== false) {
                $rawCount = $envValue;
            } elseif (isset($_ENV['GIT_CONFIG_COUNT']) && is_string($_ENV['GIT_CONFIG_COUNT'])) {
                $rawCount = $_ENV['GIT_CONFIG_COUNT'];
            }
        }

        $existingCount = 0;
        if ($rawCount !== null && preg_match('/^\d+$/', trim($rawCount)) === 1) {
            $existingCount = (int) trim($rawCount);
        }

        return [
            'GIT_CONFIG_COUNT' => (string) ($existingCount + 1),
            sprintf('GIT_CONFIG_KEY_%d', $existingCount) => sprintf('http.%s.extraHeader', $this->remoteUrl),
            sprintf('GIT_CONFIG_VALUE_%d', $existingCount) => 'Authorization: ' . $this->authorizationHeader,
        ];
    }
}
