<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Git;

use SensitiveParameter;
use SensitiveParameterValue;

final readonly class GitRemoteAuth
{
    // Secrets live inside SensitiveParameterValue so that var_dump(), print_r(),
    // var_export() and json_encode() can never reveal them; read them through the getters.
    private SensitiveParameterValue $authorizationHeader;
    private SensitiveParameterValue $secretToRedact;

    public function __construct(
        public string $remoteUrl,
        #[SensitiveParameter]
        string $authorizationHeader,
        #[SensitiveParameter]
        string $secretToRedact,
    ) {
        $this->authorizationHeader = new SensitiveParameterValue($authorizationHeader);
        $this->secretToRedact = new SensitiveParameterValue($secretToRedact);
    }

    public function getAuthorizationHeader(): string
    {
        /** @var string $value */
        $value = $this->authorizationHeader->getValue();

        return $value;
    }

    public function getSecretToRedact(): string
    {
        /** @var string $value */
        $value = $this->secretToRedact->getValue();

        return $value;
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
            sprintf('GIT_CONFIG_VALUE_%d', $existingCount) => 'Authorization: ' . $this->getAuthorizationHeader(),
        ];
    }
}
