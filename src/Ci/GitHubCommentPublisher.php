<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Ci;

use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

#[AsTaggedItem(index: CiProvider::GitHub->value)]
final readonly class GitHubCommentPublisher extends AbstractCommentPublisher
{
    private const int MAX_REPORT_BYTES = 60_000;

    protected function validateContext(CiContext $context): void
    {
        if ($context->apiBaseUrl === null || $context->repositoryId === null || $context->pullRequestId === null) {
            throw new RuntimeException('Missing GitHub Actions context (GITHUB_REPOSITORY or pull request number) required to post a PR comment.');
        }

        $commentToken = $context->getCommentToken();
        if ($commentToken === null || $commentToken === '') {
            throw new RuntimeException('Missing GitHub token required to post or update pull request comments.');
        }

        $this->encodeRepositoryPath($context->repositoryId);
    }

    protected function buildAuthHeaders(CiContext $context): array
    {
        return [
            'Authorization' => 'Bearer ' . (string) $context->getCommentToken(),
            'Accept' => 'application/vnd.github+json',
            'X-GitHub-Api-Version' => '2022-11-28',
            'User-Agent' => 'quality-notes',
        ];
    }

    protected function findExistingCommentId(CiContext $context, array $headers): ?int
    {
        $apiBaseUrl = (string) $context->apiBaseUrl;
        $encodedRepo = $this->encodeRepositoryPath((string) $context->repositoryId);
        $resolvedAuthor = $this->resolveCommentAuthor($apiBaseUrl, $headers);
        $initialUrl = sprintf(
            '%s/repos/%s/issues/%s/comments?per_page=100',
            $apiBaseUrl,
            $encodedRepo,
            rawurlencode((string) $context->pullRequestId),
        );
        $markerPrefix = self::MARKER . "\n";

        return $this->findCommentIdAcrossPages(
            $initialUrl,
            $headers,
            fn (mixed $comment): ?int => $this->extractMatchingCommentId($comment, $resolvedAuthor, $markerPrefix),
            fn (HttpResponse $response): ?string => $this->extractNextLink($response->getHeader('link'), $apiBaseUrl),
            static fn (int $page, int $statusCode): RuntimeException => new RuntimeException(sprintf('Failed to list comments on PR (HTTP %d).', $statusCode)),
            'GitHub PR comments response',
        );
    }

    protected function maxReportBytes(): int
    {
        return self::MAX_REPORT_BYTES;
    }

    protected function buildTruncationNotice(CiContext $context): string
    {
        return $context->runUrl !== null
            ? sprintf('_Report truncated due to GitHub comment size limits. See the [full Job Summary](%s)._', $context->runUrl)
            : '_Report truncated due to GitHub comment size limits._';
    }

    protected function updateMethod(): string
    {
        return 'PATCH';
    }

    protected function buildUpdateUrl(CiContext $context, int $commentId): string
    {
        return sprintf(
            '%s/repos/%s/issues/comments/%d',
            (string) $context->apiBaseUrl,
            $this->encodeRepositoryPath((string) $context->repositoryId),
            $commentId,
        );
    }

    protected function buildCreateUrl(CiContext $context): string
    {
        return sprintf(
            '%s/repos/%s/issues/%s/comments',
            (string) $context->apiBaseUrl,
            $this->encodeRepositoryPath((string) $context->repositoryId),
            rawurlencode((string) $context->pullRequestId),
        );
    }

    protected function buildUpdateFailureException(int $commentId, int $statusCode): RuntimeException
    {
        return new RuntimeException(sprintf('Failed to update PR quality comment #%d (HTTP %d).', $commentId, $statusCode));
    }

    protected function buildCreateFailureException(CiContext $context, int $statusCode): RuntimeException
    {
        return new RuntimeException(sprintf('Failed to post PR quality comment on PR #%s (HTTP %d).', (string) $context->pullRequestId, $statusCode));
    }

    private function encodeRepositoryPath(string $repositoryId): string
    {
        if (preg_match('#\A[A-Za-z0-9._-]+/[A-Za-z0-9._-]+\z#', $repositoryId) !== 1) {
            throw new RuntimeException(sprintf('Invalid GitHub repository identifier "%s": expected "owner/repo".', $repositoryId));
        }

        $segments = explode('/', $repositoryId, 2);
        if (count($segments) !== 2 || $segments[0] === '.' || $segments[0] === '..' || $segments[1] === '.' || $segments[1] === '..') {
            throw new RuntimeException(sprintf('Invalid GitHub repository identifier "%s": expected "owner/repo".', $repositoryId));
        }

        return sprintf('%s/%s', rawurlencode($segments[0]), rawurlencode($segments[1]));
    }

    /**
     * @param array<string, string> $headers
     */
    private function resolveCommentAuthor(string $apiBaseUrl, array $headers): ?string
    {
        $response = $this->httpClient->request('GET', $apiBaseUrl . '/user', $headers);
        if (!$response->isSuccessful()) {
            return null;
        }

        try {
            $decoded = $response->decodeJson('GitHub /user response');
        } catch (RuntimeException) {
            return null;
        }

        $login = $decoded['login'] ?? null;

        return is_string($login) && $login !== '' ? $login : null;
    }

    private function extractMatchingCommentId(mixed $comment, ?string $resolvedAuthor, string $markerPrefix): ?int
    {
        if (!is_array($comment)) {
            return null;
        }

        $body = $comment['body'] ?? null;
        $user = $comment['user'] ?? null;
        $userLogin = is_array($user) ? ($user['login'] ?? null) : null;
        $commentId = $comment['id'] ?? null;

        $isAuthorizedAuthor = $resolvedAuthor !== null
            ? $userLogin === $resolvedAuthor
            : $userLogin === 'github-actions[bot]';

        if ($isAuthorizedAuthor && is_string($body) && str_starts_with($body, $markerPrefix) && is_int($commentId)) {
            return $commentId;
        }

        return null;
    }

    private function extractNextLink(?string $linkHeader, string $apiBaseUrl): ?string
    {
        if ($linkHeader === null || $linkHeader === '') {
            return null;
        }

        if (preg_match('/<([^>]+)>;\s*rel="next"/', $linkHeader, $matches) !== 1) {
            return null;
        }

        $nextUrl = $matches[1];
        if (!CiHttpClient::hasSameHttpsOrigin($apiBaseUrl, $nextUrl)) {
            throw new RuntimeException(sprintf('Refusing to follow GitHub pagination Link to a different or insecure origin "%s".', $nextUrl));
        }

        return $nextUrl;
    }
}
