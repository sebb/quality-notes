<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Ci;

use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

#[AsTaggedItem(index: CiProvider::GitLab->value)]
final readonly class GitLabCommentPublisher extends AbstractCommentPublisher
{
    private const int MAX_REPORT_BYTES = 900_000;
    private const int PER_PAGE = 100;

    protected function validateContext(CiContext $context): void
    {
        if ($context->apiBaseUrl === null || $context->repositoryId === null || $context->pullRequestId === null) {
            throw new RuntimeException('Missing GitLab CI context (CI_API_V4_URL, CI_PROJECT_ID, or CI_MERGE_REQUEST_IID) required to post an MR comment.');
        }

        $commentToken = $context->getCommentToken();
        if ($commentToken === null || $commentToken === '') {
            throw new RuntimeException('Missing GITLAB_TOKEN with api scope required to post or update Merge Request comments.');
        }
    }

    protected function buildAuthHeaders(CiContext $context): array
    {
        return [
            'PRIVATE-TOKEN' => (string) $context->getCommentToken(),
            'Accept' => 'application/json',
        ];
    }

    protected function findExistingCommentId(CiContext $context, array $headers): ?int
    {
        $botUserId = $this->resolveCurrentUserId((string) $context->apiBaseUrl, $headers);
        $notesUrl = $this->buildNotesBaseUrl($context);
        $markerPrefix = self::MARKER . "\n";
        $currentPage = 1;

        return $this->findCommentIdAcrossPages(
            $this->buildPageUrl($notesUrl, $currentPage),
            $headers,
            fn (mixed $note): ?int => $this->extractMatchingNoteId($note, $botUserId, $markerPrefix),
            function (HttpResponse $response) use ($notesUrl, &$currentPage): ?string {
                $nextPage = $response->getHeader('x-next-page');
                if ($nextPage === null || preg_match('/\A[1-9]\d*\z/', trim($nextPage)) !== 1) {
                    return null;
                }

                $nextPageInt = (int) trim($nextPage);
                if ($nextPageInt <= $currentPage) {
                    return null;
                }

                $currentPage = $nextPageInt;

                return $this->buildPageUrl($notesUrl, $currentPage);
            },
            static function (int $requestNumber, int $statusCode) use (&$currentPage): RuntimeException {
                return new RuntimeException(sprintf('Failed to list GitLab MR notes on page %d (HTTP %d).', $currentPage, $statusCode));
            },
            'GitLab MR notes response',
            stopOnEmptyPage: true,
        );
    }

    protected function maxReportBytes(): int
    {
        return self::MAX_REPORT_BYTES;
    }

    protected function buildTruncationNotice(CiContext $context): string
    {
        return $context->runUrl !== null
            ? sprintf('_Report truncated due to GitLab comment size limits. See the [full CI job](%s)._', $context->runUrl)
            : '_Report truncated due to GitLab comment size limits._';
    }

    protected function updateMethod(): string
    {
        return 'PUT';
    }

    protected function buildUpdateUrl(CiContext $context, int $commentId): string
    {
        return sprintf('%s/%d', $this->buildNotesBaseUrl($context), $commentId);
    }

    protected function buildCreateUrl(CiContext $context): string
    {
        return $this->buildNotesBaseUrl($context);
    }

    protected function buildUpdateFailureException(int $commentId, int $statusCode): RuntimeException
    {
        return new RuntimeException(sprintf('Failed to update GitLab MR note #%d (HTTP %d).', $commentId, $statusCode));
    }

    protected function buildCreateFailureException(CiContext $context, int $statusCode): RuntimeException
    {
        return new RuntimeException(sprintf('Failed to create GitLab MR note (HTTP %d).', $statusCode));
    }

    private function buildNotesBaseUrl(CiContext $context): string
    {
        return sprintf(
            '%s/projects/%s/merge_requests/%s/notes',
            (string) $context->apiBaseUrl,
            rawurlencode((string) $context->repositoryId),
            rawurlencode((string) $context->pullRequestId),
        );
    }

    private function buildPageUrl(string $notesUrl, int $page): string
    {
        return sprintf('%s?per_page=%d&sort=asc&page=%d', $notesUrl, self::PER_PAGE, $page);
    }

    /**
     * @param array<string, string> $headers
     */
    private function resolveCurrentUserId(string $apiBaseUrl, array $headers): int
    {
        $response = $this->httpClient->request('GET', $apiBaseUrl . '/user', $headers);
        if (!$response->isSuccessful()) {
            throw new RuntimeException(sprintf('Failed to resolve GitLab token user (HTTP %d).', $response->statusCode));
        }

        $decoded = $response->decodeJson('GitLab /user response');
        $userId = $decoded['id'] ?? null;
        if (!is_int($userId)) {
            throw new RuntimeException('GitLab /user response did not include an integer user id.');
        }

        return $userId;
    }

    private function extractMatchingNoteId(mixed $note, int $botUserId, string $markerPrefix): ?int
    {
        if (!is_array($note)) {
            return null;
        }

        $author = $note['author'] ?? null;
        $authorId = is_array($author) ? ($author['id'] ?? null) : null;
        $body = $note['body'] ?? null;
        $noteId = $note['id'] ?? null;

        if ($authorId === $botUserId && is_string($body) && str_starts_with($body, $markerPrefix) && is_int($noteId)) {
            return $noteId;
        }

        return null;
    }
}
