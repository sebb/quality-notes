<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Ci;

use Sebb\QualityNotes\Git\GitRemoteAuth;

final readonly class GitRemoteAuthFactory
{
    public function createFromCiContext(CiContext $context, ?string $existingRemoteUrl): ?GitRemoteAuth
    {
        if ($context->provider !== CiProvider::GitLab || $context->gitPushToken === null || $context->gitPushToken === '') {
            return null;
        }

        $targetUrl = $existingRemoteUrl;
        if ($targetUrl === null) {
            if ($context->gitProjectUrl === null) {
                return null;
            }

            $projectUrl = rtrim($context->gitProjectUrl, '/');
            $targetUrl = str_ends_with($projectUrl, '.git') ? $projectUrl : $projectUrl . '.git';
        }

        if (!str_starts_with(strtolower($targetUrl), 'https://')) {
            return null;
        }

        $cleanUrl = $this->stripHttpsUserInfo($targetUrl);
        if ($cleanUrl === null) {
            return null;
        }

        return new GitRemoteAuth(
            remoteUrl: $cleanUrl,
            authorizationHeader: 'Basic ' . base64_encode('gitlab-ci-token:' . $context->gitPushToken),
            secretToRedact: $context->gitPushToken,
        );
    }

    private function stripHttpsUserInfo(string $url): ?string
    {
        if (preg_match('#\A(https://)(?:[^/@]*@)?([^/@]+)(/.*)?\z#i', $url, $matches) !== 1) {
            return null;
        }

        return sprintf('%s%s%s', $matches[1], $matches[2], $matches[3] ?? '');
    }
}
