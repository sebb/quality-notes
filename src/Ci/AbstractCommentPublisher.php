<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Ci;

use RuntimeException;

abstract readonly class AbstractCommentPublisher implements CommentPublisherInterface
{
    protected const int MAX_PAGES = 100;

    public function __construct(
        protected CiHttpClient $httpClient,
        protected CommentBodyFormatter $bodyFormatter,
    ) {
    }

    final public function publish(CiContext $context, string $markdownReport): CommentAction
    {
        $this->validateContext($context);
        $headers = $this->buildAuthHeaders($context);
        $existingCommentId = $this->findExistingCommentId($context, $headers);

        $body = $this->bodyFormatter->format(
            self::MARKER,
            $markdownReport,
            $this->maxReportBytes(),
            $this->buildTruncationNotice($context),
        );
        $payload = json_encode(['body' => $body], JSON_THROW_ON_ERROR);
        $writeHeaders = $headers + ['Content-Type' => 'application/json'];

        if ($existingCommentId !== null) {
            $response = $this->httpClient->request(
                $this->updateMethod(),
                $this->buildUpdateUrl($context, $existingCommentId),
                $writeHeaders,
                $payload,
            );
            if (!$response->isSuccessful()) {
                throw $this->buildUpdateFailureException($existingCommentId, $response->statusCode);
            }

            return CommentAction::Updated;
        }

        $response = $this->httpClient->request(
            'POST',
            $this->buildCreateUrl($context),
            $writeHeaders,
            $payload,
        );
        if (!$response->isSuccessful()) {
            throw $this->buildCreateFailureException($context, $response->statusCode);
        }

        return CommentAction::Created;
    }

    abstract protected function validateContext(CiContext $context): void;

    /**
     * @return array<string, string>
     */
    abstract protected function buildAuthHeaders(CiContext $context): array;

    /**
     * @param array<string, string> $headers
     */
    abstract protected function findExistingCommentId(CiContext $context, array $headers): ?int;

    abstract protected function maxReportBytes(): int;

    abstract protected function buildTruncationNotice(CiContext $context): string;

    abstract protected function updateMethod(): string;

    abstract protected function buildUpdateUrl(CiContext $context, int $commentId): string;

    abstract protected function buildCreateUrl(CiContext $context): string;

    abstract protected function buildUpdateFailureException(int $commentId, int $statusCode): RuntimeException;

    abstract protected function buildCreateFailureException(CiContext $context, int $statusCode): RuntimeException;

    /**
     * @param array<string, string>                $headers
     * @param callable(mixed): ?int                $itemMatcher
     * @param callable(HttpResponse, int): ?string $nextPageUrlResolver
     * @param callable(int, int): RuntimeException $httpErrorFactory
     */
    final protected function findCommentIdAcrossPages(
        string $initialUrl,
        array $headers,
        callable $itemMatcher,
        callable $nextPageUrlResolver,
        callable $httpErrorFactory,
        string $decodeContextLabel,
        bool $stopOnEmptyPage = false,
    ): ?int {
        $nextUrl = $initialUrl;

        for ($page = 1; $page <= self::MAX_PAGES && $nextUrl !== null; ++$page) {
            $response = $this->httpClient->request('GET', $nextUrl, $headers);
            if (!$response->isSuccessful()) {
                throw $httpErrorFactory($page, $response->statusCode);
            }

            $items = $response->decodeJson($decodeContextLabel);
            if ($stopOnEmptyPage && $items === []) {
                return null;
            }

            foreach ($items as $item) {
                $matchedId = $itemMatcher($item);
                if ($matchedId !== null) {
                    return $matchedId;
                }
            }

            $nextUrl = $nextPageUrlResolver($response, $page);
        }

        // The page budget ran out while the server still advertised another page (or a
        // cyclic next-link kept us looping): the sticky comment may exist beyond what we
        // scanned, so fail closed rather than reporting "not found" and posting a duplicate.
        if ($nextUrl !== null) {
            throw new RuntimeException(sprintf('Stopped scanning for the existing sticky comment after %d pages; refusing to post a possible duplicate.', self::MAX_PAGES));
        }

        return null;
    }
}
