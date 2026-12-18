<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Command;

use InvalidArgumentException;
use Sebb\QualityNotes\Command\Input\GitNotesInput;
use Sebb\QualityNotes\Report\ReportFileWriter;
use Sebb\QualityNotes\Report\Trend\HtmlTrendFormatter;
use Sebb\QualityNotes\Report\Trend\MermaidTrendFormatter;
use Sebb\QualityNotes\Report\Trend\TrendReportBuilder;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\MapInput;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'report',
    description: 'Generate trend reports and charts (static HTML or Mermaid) from recorded quality history.',
)]
final readonly class ReportCommand
{
    public const int DEFAULT_LIMIT = 50;

    public function __construct(
        private ConsoleIo $io,
        private CommandRuntimeFactory $runtimeFactory,
        private TrendReportBuilder $reportBuilder,
        private HtmlTrendFormatter $htmlFormatter,
        private MermaidTrendFormatter $mermaidFormatter,
        private ReportFileWriter $fileWriter,
    ) {
    }

    public function __invoke(
        OutputInterface $output,
        #[MapInput]
        GitNotesInput $gitNotes,
        #[Argument(description: 'Git commit reference or double-/triple-dot range to inspect (e.g. "v0.1.0..v0.2.0", "main..HEAD")')]
        ?string $range = null,
        #[Option(description: 'Maximum number of commits to inspect (defaults to 50 unless a double-/triple-dot range is given)', shortcut: 'l')]
        ?int $limit = null,
        #[Option(description: 'Branch or commit reference to inspect (defaults to "HEAD"; cannot be combined with the range argument)', shortcut: 'b')]
        ?string $branch = null,
        #[Option(description: 'Follow only the first parent commit upon seeing a merge commit (use --no-first-parent to include merged branches)')]
        bool $firstParent = true,
        #[Option(description: 'Output format: "html" or "mermaid"', shortcut: 'f')]
        string $format = 'html',
        #[Option(description: 'Write the generated report to this file path instead of stdout')]
        ?string $out = null,
        #[Option(description: 'Custom report title')]
        ?string $title = null,
        #[Option(description: 'Workspace root path (defaults to current working directory)', shortcut: 'w')]
        ?string $workspace = null,
    ): int {
        return $this->io->run($output, function () use (
            $output,
            $gitNotes,
            $range,
            $limit,
            $branch,
            $firstParent,
            $format,
            $out,
            $title,
            $workspace,
        ): int {
            $normalizedFormat = strtolower($format);
            if ($normalizedFormat !== 'html' && $normalizedFormat !== 'mermaid') {
                throw new InvalidArgumentException(sprintf('Unsupported report format "%s". Expected "html" or "mermaid".', $format));
            }

            $runtime = $this->runtimeFactory->createForWorkspace($gitNotes, $workspace);
            $target = HistoryTarget::resolve($range, $branch, $limit, self::DEFAULT_LIMIT);

            if ($gitNotes->fetch) {
                $runtime->storage->fetchNotes($runtime->ref, $runtime->remote);
            }

            $entries = $runtime->storage->getHistory(
                limit: $target->limit,
                revisionRange: $target->revisionRange,
                notesRef: $runtime->ref,
                includeNotes: true,
                firstParentOnly: $firstParent,
            );

            $displayRange = $target->revisionRange === 'HEAD'
                ? ($runtime->storage->getCurrentBranchName() ?? $target->revisionRange)
                : $target->revisionRange;
            $report = $this->reportBuilder->build($entries, $displayRange, $title);
            $rendered = $normalizedFormat === 'mermaid'
                ? $this->mermaidFormatter->format($report)
                : $this->htmlFormatter->format($report);

            if ($out !== null) {
                $this->fileWriter->write($out, $rendered, 'trend report');
                $output->writeln(sprintf('<info>Trend report written to %s.</info>', $out));

                return Command::SUCCESS;
            }

            $output->write($rendered);

            return Command::SUCCESS;
        });
    }
}
