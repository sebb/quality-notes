<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Support;

use ArrayObject;
use PHPUnit\Framework\Assert;
use Sebb\QualityNotes\Ci\CiHttpClient;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final readonly class FakeCiHttpClient
{
    /**
     * @return ArrayObject<int, array{method: string, url: string, body: ?string}>
     */
    public static function newCallLog(): ArrayObject
    {
        return new ArrayObject();
    }

    /**
     * @param list<MockResponse>                                                   $responses
     * @param ?ArrayObject<int, array{method: string, url: string, body: ?string}> $calls
     */
    public static function create(array $responses = [], ?ArrayObject $calls = null): CiHttpClient
    {
        $queue = $responses;
        $mock = new MockHttpClient(static function (string $method, string $url, array $options) use (&$queue, $calls): MockResponse {
            if ($calls !== null) {
                $calls[] = [
                    'method' => $method,
                    'url' => $url,
                    'body' => is_string($options['body'] ?? null) ? $options['body'] : null,
                ];
            }

            return array_shift($queue) ?? new MockResponse('No mock response configured.', ['http_code' => 500]);
        });

        return new CiHttpClient($mock);
    }

    /**
     * @param ArrayObject<int, array{method: string, url: string, body: ?string}> $calls
     */
    public static function assertCall(
        ArrayObject $calls,
        int $index,
        string $method,
        string $url,
        ?string $bodyContains = null,
    ): void {
        $call = $calls[$index] ?? null;
        Assert::assertIsArray($call);
        Assert::assertSame($method, $call['method']);
        Assert::assertSame($url, $call['url']);

        if ($bodyContains !== null) {
            $rawBody = $call['body'] ?? '';
            $decoded = json_decode($rawBody, true);
            $textToCheck = is_array($decoded) && is_string($decoded['body'] ?? null) ? $decoded['body'] : $rawBody;
            Assert::assertStringContainsString($bodyContains, $textToCheck);
        }
    }
}
