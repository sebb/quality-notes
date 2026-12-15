<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Ci;

use RuntimeException;
use SensitiveParameter;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class CiHttpClient
{
    public const int DEFAULT_MAX_RESPONSE_BYTES = 5_242_880;
    public const int DEFAULT_MAX_REDIRECTS = 3;

    public function __construct(
        private HttpClientInterface $client,
        private int $maxResponseBytes = self::DEFAULT_MAX_RESPONSE_BYTES,
        private int $maxRedirects = self::DEFAULT_MAX_REDIRECTS,
    ) {
    }

    /**
     * @param array<string, string> $headers
     */
    public function request(string $method, string $url, #[SensitiveParameter] array $headers = [], ?string $body = null): HttpResponse
    {
        $currentMethod = $method;
        $currentUrl = $url;
        $currentHeaders = $headers;
        $currentBody = $body;

        for ($redirectCount = 0;; ++$redirectCount) {
            $response = $this->sendRequest($currentMethod, $currentUrl, $currentHeaders, $currentBody);
            $location = $this->extractRedirectLocation($response);
            if ($location === null) {
                return $response;
            }

            if ($redirectCount >= $this->maxRedirects) {
                throw new RuntimeException(sprintf('HTTP %s request to "%s" exceeded the maximum of %d redirects.', $method, $url, $this->maxRedirects));
            }

            $nextUrl = $this->resolveRedirectUrl($currentUrl, $location);
            if (!self::hasSameHttpsOrigin($currentUrl, $nextUrl)) {
                throw new RuntimeException(sprintf('Refusing to follow HTTP redirect from "%s" to a different or insecure origin "%s".', $currentUrl, $nextUrl));
            }

            if ($response->statusCode === 303 || (in_array($response->statusCode, [301, 302], true) && strtoupper($currentMethod) === 'POST')) {
                $currentMethod = 'GET';
                $currentBody = null;
                $currentHeaders = $this->stripBodyHeaders($currentHeaders);
            }

            $currentUrl = $nextUrl;
        }
    }

    public static function hasSameHttpsOrigin(string $baseUrl, string $candidateUrl): bool
    {
        $baseParts = parse_url($baseUrl);
        $candidateParts = parse_url($candidateUrl);
        if (!is_array($baseParts) || !is_array($candidateParts)) {
            return false;
        }

        $baseScheme = strtolower($baseParts['scheme'] ?? '');
        $candidateScheme = strtolower($candidateParts['scheme'] ?? '');
        $baseHost = strtolower($baseParts['host'] ?? '');
        $candidateHost = strtolower($candidateParts['host'] ?? '');
        if ($baseScheme !== 'https' || $candidateScheme !== 'https' || $baseHost === '' || $candidateHost === '') {
            return false;
        }

        return $baseHost === $candidateHost
            && ($baseParts['port'] ?? 443) === ($candidateParts['port'] ?? 443);
    }

    /**
     * @param array<string, string> $headers
     */
    private function sendRequest(string $method, string $url, #[SensitiveParameter] array $headers, ?string $body): HttpResponse
    {
        if (!str_starts_with(strtolower($url), 'https://')) {
            throw new RuntimeException(sprintf('Refusing to send CI HTTP request to non-HTTPS URL "%s".', $url));
        }

        $options = [
            'headers' => $headers,
            'max_redirects' => 0,
        ];

        if ($body !== null) {
            $options['body'] = $body;
        }

        $content = '';
        $bytes = 0;

        try {
            $response = $this->client->request($method, $url, $options);
            $statusCode = $response->getStatusCode();
            $responseHeaders = $response->getHeaders(false);

            foreach ($this->client->stream($response) as $chunk) {
                $piece = $chunk->getContent();
                if ($piece === '') {
                    continue;
                }

                $bytes += strlen($piece);
                if ($bytes > $this->maxResponseBytes) {
                    $response->cancel();

                    throw new RuntimeException(sprintf('HTTP %s response from "%s" exceeded the %d-byte limit.', $method, $url, $this->maxResponseBytes));
                }

                $content .= $piece;
            }
        } catch (TransportExceptionInterface $e) {
            throw new RuntimeException(sprintf('HTTP %s request to "%s" failed: %s', $method, $url, $e->getMessage()), previous: $e);
        }

        return new HttpResponse(
            statusCode: $statusCode,
            headers: $responseHeaders,
            body: $content,
        );
    }

    /**
     * @param array<string, string> $headers
     *
     * @return array<string, string>
     */
    private function stripBodyHeaders(array $headers): array
    {
        $filtered = [];
        foreach ($headers as $name => $value) {
            if (in_array(strtolower($name), ['content-type', 'content-length'], true)) {
                continue;
            }

            $filtered[$name] = $value;
        }

        return $filtered;
    }

    private function extractRedirectLocation(HttpResponse $response): ?string
    {
        if (!in_array($response->statusCode, [301, 302, 303, 307, 308], true)) {
            return null;
        }

        $location = $response->getHeader('location');

        return $location !== null && trim($location) !== '' ? trim($location) : null;
    }

    private function resolveRedirectUrl(string $baseUrl, string $location): string
    {
        if (preg_match('/^[a-zA-Z][a-zA-Z0-9+.-]*:/', $location) === 1) {
            return $location;
        }

        if (str_starts_with($location, '//')) {
            return 'https:' . $location;
        }

        $base = $this->splitBaseUrl($baseUrl);

        if (str_starts_with($location, '#')) {
            return $this->assembleUrl($base, $base['path'], $this->queryPrefix($base['query']) . $location);
        }

        if (str_starts_with($location, '?')) {
            return $this->assembleUrl($base, $base['path'], $location);
        }

        $suffixPosition = strcspn($location, '?#');

        return $this->assembleUrl(
            $base,
            $this->resolveReferencePath($base['path'], substr($location, 0, $suffixPosition)),
            substr($location, $suffixPosition),
        );
    }

    /**
     * @return array{authority: string, path: string, query: string|null}
     */
    private function splitBaseUrl(string $baseUrl): array
    {
        $parts = parse_url($baseUrl);
        $host = is_array($parts) ? ($parts['host'] ?? '') : '';
        $port = is_array($parts) && isset($parts['port']) ? ':' . $parts['port'] : '';

        return [
            'authority' => $host . $port,
            'path' => is_array($parts) && isset($parts['path']) && $parts['path'] !== '' ? $parts['path'] : '/',
            'query' => is_array($parts) ? ($parts['query'] ?? null) : null,
        ];
    }

    /**
     * @param array{authority: string, path: string, query: string|null} $base
     */
    private function assembleUrl(array $base, string $path, string $suffix): string
    {
        return sprintf('https://%s%s%s', $base['authority'], $path, $suffix);
    }

    private function queryPrefix(?string $query): string
    {
        return $query !== null ? '?' . $query : '';
    }

    private function resolveReferencePath(string $basePath, string $refPath): string
    {
        if (str_starts_with($refPath, '/')) {
            return $this->removeDotSegments($refPath);
        }

        $lastSlash = strrpos($basePath, '/');
        $baseDir = $lastSlash === false ? '/' : substr($basePath, 0, $lastSlash + 1);

        return $this->removeDotSegments($baseDir . $refPath);
    }

    private function removeDotSegments(string $path): string
    {
        $input = $path;
        $output = '';

        while ($input !== '') {
            [$input, $output] = $this->applyDotSegmentStep($input, $output);
        }

        return $output;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function applyDotSegmentStep(string $input, string $output): array
    {
        return match (true) {
            str_starts_with($input, '/./') => ['/' . substr($input, 3), $output],
            $input === '/.' => ['/', $output],
            str_starts_with($input, '/../') => ['/' . substr($input, 4), $this->removeLastSegment($output)],
            $input === '/..' => ['/', $this->removeLastSegment($output)],
            default => $this->consumePathSegment($input, $output),
        };
    }

    private function removeLastSegment(string $output): string
    {
        $lastSlash = strrpos($output, '/');

        return $lastSlash === false ? '' : substr($output, 0, $lastSlash);
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function consumePathSegment(string $input, string $output): array
    {
        $segmentStart = str_starts_with($input, '/') ? 1 : 0;
        $nextSlash = strpos($input, '/', $segmentStart);
        if ($nextSlash === false) {
            return ['', $output . $input];
        }

        return [substr($input, $nextSlash), $output . substr($input, 0, $nextSlash)];
    }
}
