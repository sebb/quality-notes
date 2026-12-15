<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Command;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Sebb\QualityNotes\Ci\CiProvider;
use Sebb\QualityNotes\Command\ConsoleIo;
use Sebb\QualityNotes\Command\FindingReportExporter;
use Sebb\QualityNotes\Coverage\CoverageSummary;
use Sebb\QualityNotes\Coverage\ItemMetrics;
use Sebb\QualityNotes\Diff\CoverageDiff;
use Sebb\QualityNotes\Diff\ItemChangeType;
use Sebb\QualityNotes\Diff\ItemDiff;
use Sebb\QualityNotes\Diff\QualityDiff;
use Sebb\QualityNotes\Report\CodeQualityFindingCollector;
use Sebb\QualityNotes\Report\GitLabCodeQualityFormatter;
use Sebb\QualityNotes\Report\ReportFileWriter;
use Sebb\QualityNotes\Report\SarifFormatter;
use Sebb\QualityNotes\Snapshot\ItemLocation;
use Sebb\QualityNotes\Snapshot\MethodHotspot;
use Sebb\QualityNotes\Snapshot\SourceMetadata;
use Symfony\Component\Console\Output\BufferedOutput;

final class FindingReportExporterTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/quality-notes-exporter-' . bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDir);
    }

    public function testExportsGitLabCodeQualityAndSarifWithSkippedPathWarnings(): void
    {
        $exporter = $this->createExporter();
        $diff = $this->createDiffWithRelativeAndOutsideFindings();

        $glPath = $this->tempDir . '/reports/gl.json';
        $sarifPath = $this->tempDir . '/reports/report.sarif';

        $glErrorOut = new BufferedOutput();
        $exporter->exportGitLabCodeQuality($glPath, $diff, 0.0, $glErrorOut, CiProvider::GitLab);

        self::assertFileExists($glPath);
        /** @var list<array{location: array{path: string}}> $decodedGl */
        $decodedGl = json_decode((string) file_get_contents($glPath), true, 512, JSON_THROW_ON_ERROR);
        self::assertCount(2, $decodedGl);
        self::assertSame('src/Sample.php', $decodedGl[0]['location']['path']);
        self::assertSame('src/Sample.php', $decodedGl[1]['location']['path']);
        self::assertStringContainsString(
            'Warning: Skipped 1 GitLab Code Quality finding(s) with non-repository-relative paths (check --workspace or --clover-root).',
            $glErrorOut->fetch(),
        );

        $sarifErrorOut = new BufferedOutput();
        $exporter->exportSarif($sarifPath, $diff, 0.0, $sarifErrorOut, CiProvider::GitHub);

        self::assertFileExists($sarifPath);
        /** @var array{version: string, runs: list<array{results: list<array<string, mixed>>}>} $decodedSarif */
        $decodedSarif = json_decode((string) file_get_contents($sarifPath), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('2.1.0', $decodedSarif['version']);
        self::assertCount(2, $decodedSarif['runs'][0]['results']);
        self::assertStringContainsString(
            '::warning::Skipped 1 SARIF finding(s) with non-repository-relative paths (check --workspace or --clover-root).',
            $sarifErrorOut->fetch(),
        );
    }

    public function testExportPropagatesWriteFailure(): void
    {
        $exporter = $this->createExporter();
        $diff = new QualityDiff();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Failed to write SARIF report');

        $exporter->exportSarif($this->tempDir, $diff, 0.0, new BufferedOutput());
    }

    private function createExporter(): FindingReportExporter
    {
        $collector = new CodeQualityFindingCollector();

        return new FindingReportExporter(
            new GitLabCodeQualityFormatter($collector),
            new SarifFormatter($collector),
            new ReportFileWriter(),
            new ConsoleIo(),
        );
    }

    private function createDiffWithRelativeAndOutsideFindings(): QualityDiff
    {
        $relHotspot = new MethodHotspot('App\\Sample', 'run', 'src/Sample.php', 5, 42.0);
        $outsideHotspot = new MethodHotspot('App\\Outside', 'fail', '/outside/Outside.php', 8, 55.0);

        $coverage = new CoverageSummary(
            project: new ItemMetrics(20, 10, maxCrap: 55.0, crapHotspots: 2),
            items: [
                'App\\Sample' => new ItemMetrics(10, 8, maxCrap: 42.0, crapHotspots: 1),
                'App\\Outside' => new ItemMetrics(10, 2, maxCrap: 55.0, crapHotspots: 1),
            ],
        );

        return new QualityDiff(
            coverage: new CoverageDiff(
                current: $coverage,
                baseline: new CoverageSummary(new ItemMetrics(20, 18)),
                changedItems: [
                    'App\\Sample' => new ItemDiff('App\\Sample', ItemChangeType::Modified, new ItemMetrics(10, 9), new ItemMetrics(10, 8)),
                ],
            ),
            metadata: new SourceMetadata(
                itemLocations: [
                    'App\\Sample' => new ItemLocation('src/Sample.php', 3),
                    'App\\Outside' => new ItemLocation('/outside/Outside.php', 3),
                ],
                crapHotspots: [$relHotspot, $outsideHotspot],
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
