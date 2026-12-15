<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Ci;

use JsonException;
use RuntimeException;

final readonly class HttpResponse
{
    /**
     * @param array<string, list<string>> $headers
     */
    public function __construct(
        public int $statusCode,
        public array $headers,
        public string $body,
    ) {
    }

    public function getHeader(string $name): ?string
    {
        $values = $this->getHeaders($name);
        if ($values === []) {
            return null;
        }

        return implode(', ', $values);
    }

    /**
     * @return list<string>
     */
    public function getHeaders(string $name): array
    {
        $lowerName = strtolower($name);
        if (isset($this->headers[$lowerName])) {
            return $this->headers[$lowerName];
        }

        foreach ($this->headers as $headerName => $values) {
            if (strtolower((string) $headerName) === $lowerName) {
                return $values;
            }
        }

        return [];
    }

    public function isSuccessful(): bool
    {
        return $this->statusCode >= 200 && $this->statusCode < 300;
    }

    /**
     * @return array<mixed>
     */
    public function decodeJson(string $contextLabel): array
    {
        try {
            $decoded = json_decode($this->body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException(sprintf('Invalid JSON in %s: %s', $contextLabel, $e->getMessage()), previous: $e);
        }

        if (!is_array($decoded)) {
            throw new RuntimeException(sprintf('Expected JSON object or array in %s.', $contextLabel));
        }

        return $decoded;
    }
}
