<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Command;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Sebb\QualityNotes\Ci\CiContext;
use Sebb\QualityNotes\Ci\CiProvider;
use Sebb\QualityNotes\Ci\CommentAction;
use Sebb\QualityNotes\Ci\CommentPublisherInterface;
use Sebb\QualityNotes\Command\CiReportPublisher;
use Sebb\QualityNotes\Command\ConsoleIo;
use Sebb\QualityNotes\Command\FindingReportExporter;
use Sebb\QualityNotes\Coverage\CoverageSummary;
use Sebb\QualityNotes\Coverage\ItemMetrics;
use Sebb\QualityNotes\Diff\CoverageDiff;
use Sebb\QualityNotes\Diff\ItemChangeType;
use Sebb\QualityNotes\Diff\ItemDiff;
use Sebb\QualityNotes\Diff\QualityDiff;
use Sebb\QualityNotes\Diff\QualityGates;
use Sebb\QualityNotes\Report\CodeQualityFindingCollector;
use Sebb\QualityNotes\Report\ConsoleFormatter;
use Sebb\QualityNotes\Report\ConsoleStyleHelper;
use Sebb\QualityNotes\Report\GitHubAnnotationsFormatter;
use Sebb\QualityNotes\Report\GitLabCodeQualityFormatter;
use Sebb\QualityNotes\Report\MarkdownCoverageOnlyFormatter;
use Sebb\QualityNotes\Report\MarkdownFormatter;
use Sebb\QualityNotes\Report\MarkdownPrimitives;
use Sebb\QualityNotes\Report\MarkdownSummaryFormatter;
use Sebb\QualityNotes\Report\MarkdownUnifiedCellFormatter;
use Sebb\QualityNotes\Report\MarkdownUnifiedTableFormatter;
use Sebb\QualityNotes\Report\ReportFileWriter;
use Sebb\QualityNotes\Report\ReportItemSorter;
use Sebb\QualityNotes\Report\SarifFormatter;
use Sebb\QualityNotes\Report\UnifiedItemTableBuilder;
use Sebb\QualityNotes\Snapshot\ItemLocation;
use Sebb\QualityNotes\Snapshot\MethodHotspot;
use Sebb\QualityNotes\Snapshot\SourceMetadata;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Contracts\Service\ServiceProviderInterface;

final class CiReportPublisherTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/quality-notes-ci-pub-' . bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDir);
    }

    public function testWarnIgnoredRecordOutputsOnlyInRecordModeWhenOutputsConfigured(): void
    {
        $publisher = $this->createPublisher([]);

        $compareOut = new BufferedOutput();
        $publisher->warnIgnoredRecordOutputs(true, 'a.md', 'gl.json', 'q.sarif', CiProvider::GitHub, $compareOut);
        self::assertSame('', $compareOut->fetch());

        $emptyOut = new BufferedOutput();
        $publisher->warnIgnoredRecordOutputs(false, null, null, null, CiProvider::GitHub, $emptyOut);
        self::assertSame('', $emptyOut->fetch());

        $recordOut = new BufferedOutput();
        $publisher->warnIgnoredRecordOutputs(false, 'a.md', null, 'q.sarif', CiProvider::GitHub, $recordOut);
        self::assertStringContainsString('::warning::Ignoring configured report output(s) (markdownOut, sarif) in --mode=record.', $recordOut->fetch());
    }

    public function testPublishCompareReportsWritesOutputsCommentsAnnotationsAndEvaluatesGates(): void
    {
        $gitHubPublisher = new class implements CommentPublisherInterface {
            public ?string $capturedMarkdown = null;

            public function publish(CiContext $context, string $markdownReport): CommentAction
            {
                $this->capturedMarkdown = $markdownReport;

                return CommentAction::Updated;
            }
        };

        $publisher = $this->createPublisher([
            CiProvider::GitHub->value => $gitHubPublisher,
        ]);

        $stepSummary = $this->tempDir . '/step-summary.md';
        $markdownOut = $this->tempDir . '/report.md';
        $glPath = $this->tempDir . '/gl.json';
        $sarifPath = $this->tempDir . '/quality.sarif';

        $context = new CiContext(
            provider: CiProvider::GitHub,
            baseBranch: 'main',
            isDefaultBranchPush: false,
            pullRequestId: '42',
            stepSummaryPath: $stepSummary,
        );

        $diff = $this->createDiff(includeOutsideFinding: true);
        $gates = new QualityGates(maxDrop: 2.0);
        $stdout = new BufferedOutput();
        $stderr = new BufferedOutput();

        $passed = $publisher->publishCompareReports(
            $diff,
            $gates,
            $context,
            $markdownOut,
            comment: true,
            gitlabCodequality: $glPath,
            sarif: $sarifPath,
            githubAnnotations: true,
            output: $stdout,
            errorOutput: $stderr,
        );

        self::assertFalse($passed);
        self::assertFileExists($markdownOut);
        self::assertFileExists($stepSummary);
        self::assertFileExists($glPath);
        self::assertFileExists($sarifPath);
        self::assertNotNull($gitHubPublisher->capturedMarkdown);
        self::assertSame($gitHubPublisher->capturedMarkdown, file_get_contents($markdownOut));
        self::assertSame($gitHubPublisher->capturedMarkdown, file_get_contents($stepSummary));

        $stdoutText = $stdout->fetch();
        $stderrText = $stderr->fetch();

        self::assertStringContainsString('Test Coverage:', $stdoutText);
        self::assertStringContainsString('Updated PR #42 quality comment.', $stdoutText);
        self::assertStringContainsString('::warning file=src/Sample.php,line=5,title=CRAP index hotspot::', $stdoutText);

        self::assertStringContainsString('::warning::Skipped 1 GitLab Code Quality finding(s)', $stderrText);
        self::assertStringContainsString('::warning::Skipped 1 SARIF finding(s)', $stderrText);
        self::assertStringContainsString('::warning::Skipped 1 GitHub Actions annotation(s)', $stderrText);
        self::assertStringContainsString('exceeds the maximum allowed drop', $stderrText);
    }

    public function testPublishCompareReportsHandlesNonFatalCommentAndStepSummaryFailures(): void
    {
        $throwingPublisher = new class implements CommentPublisherInterface {
            public function publish(CiContext $context, string $markdownReport): CommentAction
            {
                throw new RuntimeException('Comment API failed');
            }
        };

        $publisher = $this->createPublisher([
            CiProvider::GitLab->value => $throwingPublisher,
        ]);

        // Step summary points to directory (fails append cleanly) + GitLab comment publisher throws + --github-annotations on GitLab warns
        $context = new CiContext(
            provider: CiProvider::GitLab,
            baseBranch: 'main',
            isDefaultBranchPush: false,
            pullRequestId: '9',
            stepSummaryPath: $this->tempDir,
        );

        $stdout = new BufferedOutput();
        $stderr = new BufferedOutput();

        $passed = $publisher->publishCompareReports(
            $this->createDiff(includeOutsideFinding: false),
            new QualityGates(),
            $context,
            markdownOut: null,
            comment: true,
            gitlabCodequality: null,
            sarif: null,
            githubAnnotations: true,
            output: $stdout,
            errorOutput: $stderr,
        );

        self::assertTrue($passed);
        $stderrText = $stderr->fetch();
        self::assertStringContainsString('Warning: Failed to append quality report to step summary', $stderrText);
        self::assertStringContainsString('Warning: Comment API failed', $stderrText);
        self::assertStringContainsString('Warning: Skipping --github-annotations because CI provider is "gitlab" (expected "github").', $stderrText);
    }

    public function testPublishCompareReportsWarnsWhenCommentPublisherIsMissing(): void
    {
        $publisher = $this->createPublisher([]);
        $context = new CiContext(
            provider: CiProvider::GitHub,
            baseBranch: 'main',
            isDefaultBranchPush: false,
            pullRequestId: '7',
        );

        $stdout = new BufferedOutput();
        $stderr = new BufferedOutput();

        $passed = $publisher->publishCompareReports(
            $this->createDiff(includeOutsideFinding: false),
            new QualityGates(),
            $context,
            markdownOut: null,
            comment: true,
            gitlabCodequality: null,
            sarif: null,
            githubAnnotations: false,
            output: $stdout,
            errorOutput: $stderr,
        );

        self::assertTrue($passed);
        self::assertStringContainsString(
            '::warning::No comment publisher is configured for CI provider "github".',
            $stderr->fetch(),
        );
    }

    /**
     * @param array<string, CommentPublisherInterface> $publishers
     */
    private function createPublisher(array $publishers): CiReportPublisher
    {
        $collector = new CodeQualityFindingCollector();
        $io = new ConsoleIo();
        $fileWriter = new ReportFileWriter();

        $locator = new /** @implements ServiceProviderInterface<CommentPublisherInterface> */ class($publishers) implements ServiceProviderInterface {
            /**
             * @param array<string, CommentPublisherInterface> $publishers
             */
            public function __construct(private array $publishers)
            {
            }

            public function get(string $id): CommentPublisherInterface
            {
                return $this->publishers[$id];
            }

            public function has(string $id): bool
            {
                return isset($this->publishers[$id]);
            }

            public function getProvidedServices(): array
            {
                return array_map(static fn (CommentPublisherInterface $p): string => $p::class, $this->publishers);
            }
        };

        $sorter = new ReportItemSorter();
        $markdownPrimitives = new MarkdownPrimitives();

        return new CiReportPublisher(
            new ConsoleFormatter(new ConsoleStyleHelper(), $sorter),
            new MarkdownFormatter(
                new MarkdownCoverageOnlyFormatter($markdownPrimitives, $sorter),
                new MarkdownSummaryFormatter($markdownPrimitives),
                new MarkdownUnifiedTableFormatter(
                    new UnifiedItemTableBuilder(),
                    new MarkdownUnifiedCellFormatter($markdownPrimitives),
                    $markdownPrimitives,
                ),
            ),
            new GitHubAnnotationsFormatter($collector),
            new FindingReportExporter(
                new GitLabCodeQualityFormatter($collector),
                new SarifFormatter($collector),
                $fileWriter,
                $io,
            ),
            $fileWriter,
            $io,
            $locator,
        );
    }

    private function createDiff(bool $includeOutsideFinding): QualityDiff
    {
        $hotspots = [new MethodHotspot('App\\Sample', 'run', 'src/Sample.php', 5, 42.0)];
        $locations = ['App\\Sample' => new ItemLocation('src/Sample.php', 3)];
        $items = ['App\\Sample' => new ItemMetrics(100, 75, maxCrap: 42.0, crapHotspots: 1)];

        if ($includeOutsideFinding) {
            $hotspots[] = new MethodHotspot('App\\Outside', 'fail', '/outside/Outside.php', 8, 55.0);
            $locations['App\\Outside'] = new ItemLocation('/outside/Outside.php', 3);
            $items['App\\Outside'] = new ItemMetrics(10, 5, maxCrap: 55.0, crapHotspots: 1);
        }

        return new QualityDiff(
            coverage: new CoverageDiff(
                current: new CoverageSummary(
                    project: new ItemMetrics(100, 75, maxCrap: 42.0, crapHotspots: 1),
                    items: $items,
                ),
                baseline: new CoverageSummary(new ItemMetrics(100, 90)),
                baselineCommit: 'abc1234def5678',
                changedItems: [
                    'App\\Sample' => new ItemDiff('App\\Sample', ItemChangeType::Modified, new ItemMetrics(100, 90), new ItemMetrics(100, 75)),
                ],
            ),
            metadata: new SourceMetadata(
                itemLocations: $locations,
                crapHotspots: $hotspots,
            ),
        );
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $items = scandir($dir);
        if ($items === false) {
            return;
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }

            $path = $dir . '/' . $item;
            if (is_dir($path)) {
                $this->removeDirectory($path);
            } else {
                unlink($path);
            }
        }

        rmdir($dir);
    }
}
