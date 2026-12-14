<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Ci;

use ArrayObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Sebb\QualityNotes\Ci\CiContext;
use Sebb\QualityNotes\Ci\CiHttpClient;
use Sebb\QualityNotes\Ci\CiProvider;
use Sebb\QualityNotes\Ci\CommentAction;
use Sebb\QualityNotes\Ci\CommentBodyFormatter;
use Sebb\QualityNotes\Ci\CommentPublisherInterface;
use Sebb\QualityNotes\Ci\GitHubCommentPublisher;
use Sebb\QualityNotes\Ci\GitLabCommentPublisher;
use Sebb\QualityNotes\Ci\HttpResponse;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class CommentPublisherTest extends TestCase
{
    public function testHttpResponseHelpersAndJsonDecoding(): void
    {
        $response = new HttpResponse(201, ['content-type' => ['application/json']], '{"id":5}');

        self::assertTrue($response->isSuccessful());
        self::assertSame('application/json', $response->getHeader('Content-Type'));
        self::assertNull($response->getHeader('X-Missing'));
        self::assertSame(['id' => 5], $response->decodeJson('test'));

        $multiLineResponse = new HttpResponse(200, [
            'Link' => [
                '<https://api.github.com/p2>; rel="prev"',
                '<https://api.github.com/p3>; rel="next"',
            ],
        ], '[]');
        self::assertSame(
            '<https://api.github.com/p2>; rel="prev", <https://api.github.com/p3>; rel="next"',
            $multiLineResponse->getHeader('link'),
        );
        self::assertSame(
            [
                '<https://api.github.com/p2>; rel="prev"',
                '<https://api.github.com/p3>; rel="next"',
            ],
            $multiLineResponse->getHeaders('LINK'),
        );

        $emptyHeader = new HttpResponse(404, ['x-empty' => []], 'not json');
        self::assertFalse($emptyHeader->isSuccessful());
        self::assertNull($emptyHeader->getHeader('x-empty'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid JSON in test');
        $emptyHeader->decodeJson('test');
    }

    public function testHttpResponseThrowsWhenDecodedJsonIsScalar(): void
    {
        $response = new HttpResponse(200, [], '"hello"');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Expected JSON object or array in scalar test.');
        $response->decodeJson('scalar test');
    }

    public function testCommentBodyFormatterTruncatesUtf8SafelyAndClosesOpenDetailsBlocks(): void
    {
        $formatter = new CommentBodyFormatter();

        $formatted = $formatter->format(
            CommentPublisherInterface::MARKER,
            "line one\nline two\nline three\nline four",
            65,
            '_Truncated._',
        );
        self::assertSame("<!-- quality-notes-report -->\nline one\nline two\n_Truncated._\n", $formatted);
        self::assertLessThanOrEqual(65, strlen($formatted));

        $multibyteReport = "<details>\n<summary>Stats</summary>\n\n" . str_repeat('€', 30) . "\n" . str_repeat('€', 30) . "\n</details>\n";
        $multibyteFormatted = $formatter->format(
            CommentPublisherInterface::MARKER,
            $multibyteReport,
            100,
            '_Truncated._',
        );
        self::assertLessThanOrEqual(100, strlen($multibyteFormatted));
        self::assertTrue(mb_check_encoding($multibyteFormatted, 'UTF-8'));
        self::assertNotFalse(json_encode(['body' => $multibyteFormatted], JSON_THROW_ON_ERROR));
        self::assertStringContainsString("</details>\n_Truncated._\n", $multibyteFormatted);
    }

    public function testCommentBodyFormatterEnforcesTotalByteBudgetAndClosesUnclosedCodeFencesBeforeDetails(): void
    {
        $formatter = new CommentBodyFormatter();

        $justOverBudgetReport = "alpha\nbeta\ngamma\ndelta\nepsilon\nzeta\neta\ntheta";
        $budget = strlen($justOverBudgetReport) + 3;
        $truncatedBecauseOfMarker = $formatter->format(
            CommentPublisherInterface::MARKER,
            $justOverBudgetReport,
            $budget,
            '_T_',
        );
        self::assertLessThanOrEqual($budget, strlen($truncatedBecauseOfMarker));
        self::assertStringContainsString("beta\n_T_\n", $truncatedBecauseOfMarker);

        $backtickFenceReport = "<details>\r\n<summary>Code</summary>\r\n\r\n```php\r\n\$a = 1;\r\n<details>\r\n" . str_repeat("echo 1;\r\n", 10) . "```\r\n</details>\r\n";
        $backtickFormatted = $formatter->format(
            CommentPublisherInterface::MARKER,
            $backtickFenceReport,
            120,
            '_Truncated._',
        );
        self::assertLessThanOrEqual(120, strlen($backtickFormatted));
        self::assertTrue(mb_check_encoding($backtickFormatted, 'UTF-8'));
        self::assertStringContainsString("\n```\n</details>\n_Truncated._\n", $backtickFormatted);
        self::assertSame(1, substr_count($backtickFormatted, '</details>'));

        $tildeFenceReport = "<details>\n<summary>Tilde</summary>\n\n~~~~bash\n<details>\n" . str_repeat("ls -la\n", 10) . "~~~~\n</details>\n";
        $tildeFormatted = $formatter->format(
            CommentPublisherInterface::MARKER,
            $tildeFenceReport,
            120,
            '_Truncated._',
        );
        self::assertLessThanOrEqual(120, strlen($tildeFormatted));
        self::assertTrue(mb_check_encoding($tildeFormatted, 'UTF-8'));
        self::assertStringContainsString("\n~~~~\n</details>\n_Truncated._\n", $tildeFormatted);
        self::assertSame(1, substr_count($tildeFormatted, '</details>'));

        $tinyFormatted = $formatter->format(
            CommentPublisherInterface::MARKER,
            "line one\nline two",
            18,
            '_Truncated._',
        );
        self::assertLessThanOrEqual(18, strlen($tinyFormatted));
        self::assertTrue(mb_check_encoding($tinyFormatted, 'UTF-8'));

        $zeroBodyBudget = strlen(CommentPublisherInterface::MARKER . "\n") + strlen("\n_Truncated._\n");
        $minimalFormatted = $formatter->format(
            CommentPublisherInterface::MARKER,
            "line one\nline two",
            $zeroBodyBudget,
            '_Truncated._',
        );
        self::assertSame(CommentPublisherInterface::MARKER . "\n_Truncated._\n", $minimalFormatted);

        $closedFenceThenTruncated = "```php\necho 1;\n```\n\n" . str_repeat("after fence\n", 10);
        $closedFenceFormatted = $formatter->format(
            CommentPublisherInterface::MARKER,
            $closedFenceThenTruncated,
            80,
            '_Truncated._',
        );
        self::assertLessThanOrEqual(80, strlen($closedFenceFormatted));
        self::assertSame(2, substr_count($closedFenceFormatted, '```'));
        self::assertStringEndsWith("\n_Truncated._\n", $closedFenceFormatted);

        self::assertSame('', $formatter->format(CommentPublisherInterface::MARKER, 'anything', 0, '_Truncated._'));
    }

    public function testGitLabPublisherStopsOnShortPageOrMissingNextPageHeader(): void
    {
        $calls = $this->newCallLog();
        $http = $this->createFakeCiHttpClient([
            new MockResponse('{"id":99}', ['http_code' => 200]),
            new MockResponse(json_encode([
                'not-an-array',
                ['id' => 10, 'author' => ['id' => 11], 'body' => CommentPublisherInterface::MARKER . "\nspoof"],
            ], JSON_THROW_ON_ERROR), ['http_code' => 200]),
            new MockResponse('{"id":12}', ['http_code' => 201]),
        ], $calls);

        $publisher = $this->gitLabPublisher($http);
        $action = $publisher->publish($this->gitLabContext(), "### Report\n");

        self::assertSame(CommentAction::Created, $action);
        self::assertCount(3, $calls);
        $this->assertCall($calls, 0, 'GET', 'https://gitlab.example.com/api/v4/user');
        $this->assertCall($calls, 1, 'GET', 'https://gitlab.example.com/api/v4/projects/42/merge_requests/7/notes?per_page=100&sort=asc&page=1');
        $this->assertCall($calls, 2, 'POST', 'https://gitlab.example.com/api/v4/projects/42/merge_requests/7/notes', CommentPublisherInterface::MARKER . "\n### Report\n");
    }

    public function testGitLabPublisherUpdatesMatchingNoteAcrossPagesAndTruncatesLargeReports(): void
    {
        $calls = $this->newCallLog();
        $fullPageNotes = array_fill(0, 100, ['id' => 10, 'author' => ['id' => 123], 'body' => CommentPublisherInterface::MARKER . "\nspoof"]);
        $http = $this->createFakeCiHttpClient([
            new MockResponse('{"id":99}', ['http_code' => 200]),
            new MockResponse(json_encode($fullPageNotes, JSON_THROW_ON_ERROR), ['http_code' => 200, 'response_headers' => ['x-next-page' => ['2']]]),
            new MockResponse(json_encode([
                ['id' => 55, 'author' => ['id' => 99], 'body' => CommentPublisherInterface::MARKER . "\nold report"],
            ], JSON_THROW_ON_ERROR), ['http_code' => 200, 'response_headers' => ['x-next-page' => ['']]]),
            new MockResponse('{"id":55}', ['http_code' => 200]),
        ], $calls);

        $publisher = $this->gitLabPublisher($http);
        $largeReport = str_repeat("line\n", 200_000);
        $action = $publisher->publish($this->gitLabContext(), $largeReport);

        self::assertSame(CommentAction::Updated, $action);
        $this->assertCall(
            $calls,
            3,
            'PUT',
            'https://gitlab.example.com/api/v4/projects/42/merge_requests/7/notes/55',
            'Report truncated due to GitLab comment size limits. See the [full CI job](https://gitlab.example.com/job/1).',
        );

        $noRunUrlCalls = $this->newCallLog();
        $noRunUrlHttp = $this->createFakeCiHttpClient([
            new MockResponse('{"id":99}', ['http_code' => 200]),
            new MockResponse('[]', ['http_code' => 200, 'response_headers' => ['x-next-page' => ['']]]),
            new MockResponse('{"id":56}', ['http_code' => 201]),
        ], $noRunUrlCalls);
        self::assertSame(
            CommentAction::Created,
            $this->gitLabPublisher($noRunUrlHttp)->publish($this->gitLabContext(runUrl: null), $largeReport),
        );
        $this->assertCall(
            $noRunUrlCalls,
            2,
            'POST',
            'https://gitlab.example.com/api/v4/projects/42/merge_requests/7/notes',
            '_Report truncated due to GitLab comment size limits._',
        );
    }

    public function testGitLabPublisherValidatesMissingContextAndToken(): void
    {
        $publisher = $this->gitLabPublisher();

        try {
            $publisher->publish(new CiContext(CiProvider::GitLab, 'main', false), 'body');
            self::fail('Expected missing GitLab context exception.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('Missing GitLab CI context', $e->getMessage());
        }

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Missing GITLAB_TOKEN');
        $publisher->publish(new CiContext(
            provider: CiProvider::GitLab,
            baseBranch: 'main',
            isDefaultBranchPush: false,
            pullRequestId: '7',
            apiBaseUrl: 'https://gitlab.example.com/api/v4',
            repositoryId: '42',
            commentToken: null,
        ), 'body');
    }

    public function testGitLabPublisherThrowsOnApiFailures(): void
    {
        $calls = $this->newCallLog();
        $httpUserFail = $this->createFakeCiHttpClient([new MockResponse('{}', ['http_code' => 401])], $calls);

        try {
            $this->gitLabPublisher($httpUserFail)->publish($this->gitLabContext(), 'report');
            self::fail('Expected /user HTTP failure.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('Failed to resolve GitLab token user (HTTP 401)', $e->getMessage());
        }

        $httpBadUserId = $this->createFakeCiHttpClient([new MockResponse('{"id":"bad"}', ['http_code' => 200])], $calls);
        try {
            $this->gitLabPublisher($httpBadUserId)->publish($this->gitLabContext(), 'report');
            self::fail('Expected invalid user id exception.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('did not include an integer user id', $e->getMessage());
        }

        $httpListFail = $this->createFakeCiHttpClient([
            new MockResponse('{"id":99}', ['http_code' => 200]),
            new MockResponse('{}', ['http_code' => 500]),
        ], $calls);
        try {
            $this->gitLabPublisher($httpListFail)->publish($this->gitLabContext(), 'report');
            self::fail('Expected list failure.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('Failed to list GitLab MR notes on page 1 (HTTP 500)', $e->getMessage());
        }

        $httpPostFail = $this->createFakeCiHttpClient([
            new MockResponse('{"id":99}', ['http_code' => 200]),
            new MockResponse('[]', ['http_code' => 200]),
            new MockResponse('{}', ['http_code' => 403]),
        ], $calls);
        try {
            $this->gitLabPublisher($httpPostFail)->publish($this->gitLabContext(), 'report');
            self::fail('Expected POST failure.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('Failed to create GitLab MR note (HTTP 403)', $e->getMessage());
        }

        $fullPageNotes = array_fill(0, 100, ['id' => 1]);
        $maxPageResponses = [];
        for ($p = 1; $p <= 100; ++$p) {
            $maxPageResponses[] = new MockResponse(
                json_encode($fullPageNotes, JSON_THROW_ON_ERROR),
                ['http_code' => 200, 'response_headers' => ['x-next-page' => [(string) ($p + 1)]]],
            );
        }

        $httpMaxPages = $this->createFakeCiHttpClient([
            new MockResponse('{"id":99}', ['http_code' => 200]),
            ...$maxPageResponses,
        ], $calls);
        try {
            $this->gitLabPublisher($httpMaxPages)->publish($this->gitLabContext(), 'report');
            self::fail('Expected page-budget exhaustion to fail closed instead of creating a duplicate comment.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('Stopped scanning for the existing sticky comment after 100 pages', $e->getMessage());
        }

        $httpPutFail = $this->createFakeCiHttpClient([
            new MockResponse('{"id":99}', ['http_code' => 200]),
            new MockResponse(json_encode([
                ['id' => 55, 'author' => ['id' => 99], 'body' => CommentPublisherInterface::MARKER . "\nold"],
            ], JSON_THROW_ON_ERROR), ['http_code' => 200, 'response_headers' => ['x-next-page' => ['']]]),
            new MockResponse('{}', ['http_code' => 502]),
        ], $calls);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Failed to update GitLab MR note #55 (HTTP 502)');
        $this->gitLabPublisher($httpPutFail)->publish($this->gitLabContext(), 'report');
    }

    public function testGitHubPublisherUpdatesStickyCommentAcrossPaginationAndTruncatesLargeBody(): void
    {
        $calls = $this->newCallLog();
        $http = $this->createFakeCiHttpClient([
            new MockResponse('{"message":"Resource not accessible by integration"}', ['http_code' => 403]),
            new MockResponse(
                json_encode([
                    ['id' => 1, 'user' => ['login' => 'human', 'type' => 'User'], 'body' => CommentPublisherInterface::MARKER . "\nspoof"],
                    ['id' => 2, 'user' => ['login' => 'other-bot[bot]', 'type' => 'Bot'], 'body' => CommentPublisherInterface::MARKER . "\nother bot"],
                ], JSON_THROW_ON_ERROR),
                [
                    'http_code' => 200,
                    'response_headers' => ['link' => ['<https://api.github.com/repos/sebb/quality-notes/issues/5/comments?per_page=100&page=2>; rel="next"']],
                ],
            ),
            new MockResponse(
                json_encode([
                    ['id' => 888, 'user' => ['login' => 'github-actions[bot]', 'type' => 'Bot'], 'body' => CommentPublisherInterface::MARKER . "\nold"],
                ], JSON_THROW_ON_ERROR),
                ['http_code' => 200],
            ),
            new MockResponse('{"id":888}', ['http_code' => 200]),
        ], $calls);

        $publisher = $this->gitHubPublisher($http);
        $largeReport = str_repeat("row\n", 20_000);
        $action = $publisher->publish($this->gitHubContext(), $largeReport);

        self::assertSame(CommentAction::Updated, $action);
        $this->assertCall(
            $calls,
            3,
            'PATCH',
            'https://api.github.com/repos/sebb/quality-notes/issues/comments/888',
            'Report truncated due to GitHub comment size limits. See the [full Job Summary](https://github.com/sebb/quality-notes/actions/runs/10).',
        );

        $noRunUrlCalls = $this->newCallLog();
        $noRunUrlHttp = $this->createFakeCiHttpClient([
            new MockResponse('{"login":"github-actions[bot]"}', ['http_code' => 200]),
            new MockResponse('[]', ['http_code' => 200]),
            new MockResponse('{"id":889}', ['http_code' => 201]),
        ], $noRunUrlCalls);
        self::assertSame(
            CommentAction::Created,
            $this->gitHubPublisher($noRunUrlHttp)->publish($this->gitHubContext(runUrl: null), $largeReport),
        );
        $this->assertCall(
            $noRunUrlCalls,
            2,
            'POST',
            'https://api.github.com/repos/sebb/quality-notes/issues/5/comments',
            '_Report truncated due to GitHub comment size limits._',
        );
    }

    public function testGitHubPublisherDoesNotOverwriteOtherBotWhenAuthorIsResolvedAndRejectsCrossOriginPaginationLink(): void
    {
        $calls = $this->newCallLog();
        $http = $this->createFakeCiHttpClient([
            new MockResponse('{"login":"quality-bot"}', ['http_code' => 200]),
            new MockResponse(
                json_encode([
                    ['id' => 11, 'user' => ['login' => 'other-bot[bot]', 'type' => 'Bot'], 'body' => CommentPublisherInterface::MARKER . "\nother"],
                ], JSON_THROW_ON_ERROR),
                ['http_code' => 200],
            ),
            new MockResponse('{"id":12}', ['http_code' => 201]),
        ], $calls);

        $action = $this->gitHubPublisher($http)->publish($this->gitHubContext(), "### Summary\n");
        self::assertSame(CommentAction::Created, $action);
        $this->assertCall($calls, 2, 'POST', 'https://api.github.com/repos/sebb/quality-notes/issues/5/comments');

        foreach (['https://evil.example.com/comments?page=2', 'http://api.github.com/comments?page=2', '://bad-url'] as $badLink) {
            $badLinkCalls = $this->newCallLog();
            $badLinkHttp = $this->createFakeCiHttpClient([
                new MockResponse('{"login":"quality-bot"}', ['http_code' => 200]),
                new MockResponse('[]', [
                    'http_code' => 200,
                    'response_headers' => ['link' => [sprintf('<%s>; rel="next"', $badLink)]],
                ]),
            ], $badLinkCalls);

            try {
                $this->gitHubPublisher($badLinkHttp)->publish($this->gitHubContext(), 'body');
                self::fail('Expected cross-origin/insecure Link exception for ' . $badLink);
            } catch (RuntimeException $e) {
                self::assertStringContainsString('Refusing to follow GitHub pagination Link to a different or insecure origin', $e->getMessage());
            }
        }
    }

    public function testGitHubPublisherValidatesErrors(): void
    {
        $calls = $this->newCallLog();
        $httpCreate = $this->createFakeCiHttpClient([
            new MockResponse('{"login":"quality-bot"}', ['http_code' => 200]),
            new MockResponse(json_encode([
                'ignored-non-array',
            ], JSON_THROW_ON_ERROR), ['http_code' => 200, 'response_headers' => ['link' => ['<https://api.github.com/next>; rel="prev"']]]),
            new MockResponse('{"id":900}', ['http_code' => 201]),
        ], $calls);

        $action = $this->gitHubPublisher($httpCreate)->publish($this->gitHubContext(), "### Summary\n");
        self::assertSame(CommentAction::Created, $action);
        $this->assertCall($calls, 2, 'POST', 'https://api.github.com/repos/sebb/quality-notes/issues/5/comments');

        try {
            $this->gitHubPublisher()->publish(new CiContext(CiProvider::GitHub, 'main', false), 'body');
            self::fail('Expected missing GitHub context exception.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('Missing GitHub Actions context', $e->getMessage());
        }

        try {
            $this->gitHubPublisher()->publish(new CiContext(
                provider: CiProvider::GitHub,
                baseBranch: 'main',
                isDefaultBranchPush: false,
                pullRequestId: '5',
                apiBaseUrl: 'https://api.github.com',
                repositoryId: 'sebb/quality-notes',
                commentToken: null,
            ), 'body');
            self::fail('Expected missing GitHub token exception.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('Missing GitHub token', $e->getMessage());
        }

        $httpListFail = $this->createFakeCiHttpClient([
            new MockResponse('not-json', ['http_code' => 200]),
            new MockResponse('{}', ['http_code' => 500]),
        ], $calls);
        try {
            $this->gitHubPublisher($httpListFail)->publish($this->gitHubContext(), 'body');
            self::fail('Expected list failure.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('Failed to list comments on PR (HTTP 500)', $e->getMessage());
        }

        $httpPatchFail = $this->createFakeCiHttpClient([
            new MockResponse('{"login":"quality-bot"}', ['http_code' => 200]),
            new MockResponse(json_encode([
                ['id' => 12, 'user' => ['login' => 'quality-bot', 'type' => 'Bot'], 'body' => CommentPublisherInterface::MARKER . "\nold"],
            ], JSON_THROW_ON_ERROR), ['http_code' => 200]),
            new MockResponse('{}', ['http_code' => 422]),
        ], $calls);
        try {
            $this->gitHubPublisher($httpPatchFail)->publish($this->gitHubContext(), 'body');
            self::fail('Expected PATCH failure.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('Failed to update PR quality comment #12 (HTTP 422)', $e->getMessage());
        }

        $httpPostFail = $this->createFakeCiHttpClient([
            new MockResponse('{"login":"quality-bot"}', ['http_code' => 200]),
            new MockResponse('[]', ['http_code' => 200]),
            new MockResponse('{}', ['http_code' => 403]),
        ], $calls);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Failed to post PR quality comment on PR #5 (HTTP 403)');
        $this->gitHubPublisher($httpPostFail)->publish($this->gitHubContext(), 'body');
    }

    public function testGitLabPublisherFollowsNextPageEvenWhenCurrentPageIsShortAndStopsOnInvalidNextPage(): void
    {
        $calls = $this->newCallLog();
        $http = $this->createFakeCiHttpClient([
            new MockResponse('{"id":99}', ['http_code' => 200]),
            new MockResponse(json_encode([
                ['id' => 10, 'author' => ['id' => 11], 'body' => 'other 1'],
                ['id' => 11, 'author' => ['id' => 12], 'body' => 'other 2'],
            ], JSON_THROW_ON_ERROR), ['http_code' => 200, 'response_headers' => ['x-next-page' => ['2']]]),
            new MockResponse(json_encode([
                ['id' => 77, 'author' => ['id' => 99], 'body' => CommentPublisherInterface::MARKER . "\nold"],
            ], JSON_THROW_ON_ERROR), ['http_code' => 200, 'response_headers' => ['x-next-page' => ['']]]),
            new MockResponse('{"id":77}', ['http_code' => 200]),
        ], $calls);

        $action = $this->gitLabPublisher($http)->publish($this->gitLabContext(), "### Report\n");
        self::assertSame(CommentAction::Updated, $action);
        $this->assertCall($calls, 1, 'GET', 'https://gitlab.example.com/api/v4/projects/42/merge_requests/7/notes?per_page=100&sort=asc&page=1');
        $this->assertCall($calls, 2, 'GET', 'https://gitlab.example.com/api/v4/projects/42/merge_requests/7/notes?per_page=100&sort=asc&page=2');
        $this->assertCall($calls, 3, 'PUT', 'https://gitlab.example.com/api/v4/projects/42/merge_requests/7/notes/77');

        foreach (['1', 'abc'] as $badNextPage) {
            $stopCalls = $this->newCallLog();
            $stopHttp = $this->createFakeCiHttpClient([
                new MockResponse('{"id":99}', ['http_code' => 200]),
                new MockResponse(json_encode([
                    ['id' => 10, 'author' => ['id' => 11], 'body' => 'other'],
                ], JSON_THROW_ON_ERROR), ['http_code' => 200, 'response_headers' => ['x-next-page' => [$badNextPage]]]),
                new MockResponse('{"id":88}', ['http_code' => 201]),
            ], $stopCalls);

            self::assertSame(
                CommentAction::Created,
                $this->gitLabPublisher($stopHttp)->publish($this->gitLabContext(), "### Report\n"),
            );
            self::assertCount(3, $stopCalls);
        }
    }

    public function testGitHubPublisherRejectsInvalidRepositoryIdentifierAndFollowsMultiLineLinkHeaders(): void
    {
        foreach ([
            'owner',
            'owner/repo/../../evil',
            'owner/repo?foo=1',
            'owner/repo#frag',
            '../repo',
            'owner/.',
            'owner/..',
            'owner/repo with space',
        ] as $invalidRepo) {
            $calls = $this->newCallLog();
            $http = $this->createFakeCiHttpClient([], $calls);
            $context = new CiContext(
                provider: CiProvider::GitHub,
                baseBranch: 'main',
                isDefaultBranchPush: false,
                pullRequestId: '5',
                apiBaseUrl: 'https://api.github.com',
                repositoryId: $invalidRepo,
                commentToken: 'ghp-secret',
            );

            try {
                $this->gitHubPublisher($http)->publish($context, 'body');
                self::fail('Expected invalid GitHub repository identifier exception for ' . $invalidRepo);
            } catch (RuntimeException $e) {
                self::assertStringContainsString('Invalid GitHub repository identifier', $e->getMessage());
                self::assertCount(0, $calls);
            }
        }

        $calls = $this->newCallLog();
        $http = $this->createFakeCiHttpClient([
            new MockResponse('{"login":"quality-bot"}', ['http_code' => 200]),
            new MockResponse('[]', [
                'http_code' => 200,
                'response_headers' => [
                    'link' => [
                        '<https://api.github.com/repos/sebb/quality-notes/issues/5/comments?per_page=100&page=1>; rel="prev"',
                        '<https://api.github.com/repos/sebb/quality-notes/issues/5/comments?per_page=100&page=2>; rel="next"',
                    ],
                ],
            ]),
            new MockResponse(json_encode([
                ['id' => 321, 'user' => ['login' => 'quality-bot', 'type' => 'Bot'], 'body' => CommentPublisherInterface::MARKER . "\nold"],
            ], JSON_THROW_ON_ERROR), ['http_code' => 200]),
            new MockResponse('{"id":321}', ['http_code' => 200]),
        ], $calls);

        self::assertSame(
            CommentAction::Updated,
            $this->gitHubPublisher($http)->publish($this->gitHubContext(), "### Report\n"),
        );
        $this->assertCall($calls, 3, 'PATCH', 'https://api.github.com/repos/sebb/quality-notes/issues/comments/321');
    }

    public function testGitHubPublisherRejectsRepositoryIdentifierWithTrailingNewline(): void
    {
        $calls = $this->newCallLog();
        $http = $this->createFakeCiHttpClient([], $calls);
        $context = new CiContext(
            provider: CiProvider::GitHub,
            baseBranch: 'main',
            isDefaultBranchPush: false,
            pullRequestId: '5',
            apiBaseUrl: 'https://api.github.com',
            repositoryId: "owner/repo\n",
            commentToken: 'ghp-secret',
        );

        try {
            $this->gitHubPublisher($http)->publish($context, 'body');
            self::fail('Expected invalid GitHub repository identifier exception for trailing newline.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('Invalid GitHub repository identifier', $e->getMessage());
            self::assertCount(0, $calls);
        }
    }

    private function gitLabContext(?string $runUrl = 'https://gitlab.example.com/job/1'): CiContext
    {
        return new CiContext(
            provider: CiProvider::GitLab,
            baseBranch: 'main',
            isDefaultBranchPush: false,
            pullRequestId: '7',
            apiBaseUrl: 'https://gitlab.example.com/api/v4',
            repositoryId: '42',
            commentToken: 'glpat-secret',
            runUrl: $runUrl,
        );
    }

    private function gitHubContext(?string $runUrl = 'https://github.com/sebb/quality-notes/actions/runs/10'): CiContext
    {
        return new CiContext(
            provider: CiProvider::GitHub,
            baseBranch: 'main',
            isDefaultBranchPush: false,
            pullRequestId: '5',
            apiBaseUrl: 'https://api.github.com',
            repositoryId: 'sebb/quality-notes',
            commentToken: 'ghp-secret',
            runUrl: $runUrl,
        );
    }

    /**
     * @param ArrayObject<int, array{method: string, url: string, body: ?string}> $calls
     */
    private function assertCall(ArrayObject $calls, int $index, string $method, string $url, ?string $bodyContains = null): void
    {
        $call = $calls[$index] ?? null;
        self::assertIsArray($call);
        self::assertSame($method, $call['method']);
        self::assertSame($url, $call['url']);

        if ($bodyContains !== null) {
            $rawBody = $call['body'] ?? '';
            $decoded = json_decode($rawBody, true);
            $textToCheck = is_array($decoded) && is_string($decoded['body'] ?? null) ? $decoded['body'] : $rawBody;
            self::assertStringContainsString($bodyContains, $textToCheck);
        }
    }

    /**
     * @return ArrayObject<int, array{method: string, url: string, body: ?string}>
     */
    private function newCallLog(): ArrayObject
    {
        return new ArrayObject();
    }

    /**
     * @param list<MockResponse>                                                  $responses
     * @param ArrayObject<int, array{method: string, url: string, body: ?string}> $calls
     */
    private function createFakeCiHttpClient(array $responses, ArrayObject $calls): CiHttpClient
    {
        $queue = $responses;
        $mock = new MockHttpClient(static function (string $method, string $url, array $options) use (&$queue, $calls): MockResponse {
            $calls[] = [
                'method' => $method,
                'url' => $url,
                'body' => is_string($options['body'] ?? null) ? $options['body'] : null,
            ];

            return array_shift($queue) ?? new MockResponse('No mock response configured.', ['http_code' => 500]);
        });

        return new CiHttpClient($mock);
    }

    private function gitLabPublisher(?CiHttpClient $http = null): GitLabCommentPublisher
    {
        return new GitLabCommentPublisher(
            $http ?? new CiHttpClient(new MockHttpClient()),
            new CommentBodyFormatter(),
        );
    }

    private function gitHubPublisher(?CiHttpClient $http = null): GitHubCommentPublisher
    {
        return new GitHubCommentPublisher(
            $http ?? new CiHttpClient(new MockHttpClient()),
            new CommentBodyFormatter(),
        );
    }
}
