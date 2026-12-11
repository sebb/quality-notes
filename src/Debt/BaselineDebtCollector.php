<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Debt;

use Closure;
use InvalidArgumentException;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

final readonly class BaselineDebtCollector
{
    /** @var array<string, BaselineParserInterface> */
    private array $parsersBySlug;

    /**
     * @param iterable<BaselineParserInterface> $parsers
     */
    public function __construct(
        #[AutowireIterator('quality_notes.baseline_parser')]
        iterable $parsers,
    ) {
        $bySlug = [];
        foreach ($parsers as $parser) {
            $slug = $parser->toolSlug();
            if (isset($bySlug[$slug])) {
                throw new InvalidArgumentException(sprintf('Duplicate baseline parser registered for tool "%s".', $slug));
            }
            $bySlug[$slug] = $parser;
        }
        ksort($bySlug);

        $this->parsersBySlug = $bySlug;
    }

    /**
     * @param array<string, list<string>> $baselinesByTool
     */
    public function collectFromFiles(array $baselinesByTool, ?string $workspaceRoot = null): ?DebtSummary
    {
        return $this->collect(
            $baselinesByTool,
            static fn (BaselineParserInterface $parser, string $path): ToolDebtSummary => $parser->parseFile($path, $workspaceRoot),
        );
    }

    /**
     * @param array<string, list<string>> $baselinesByTool
     * @param Closure(string): ?string    $contentLoader
     */
    public function collectFromLoader(array $baselinesByTool, Closure $contentLoader): ?DebtSummary
    {
        return $this->collect(
            $baselinesByTool,
            static function (BaselineParserInterface $parser, string $path) use ($contentLoader): ?ToolDebtSummary {
                $content = $contentLoader($path);

                return $content === null ? null : $parser->parseContent($content, $path, $contentLoader);
            },
        );
    }

    /**
     * @param array<string, list<string>>                                $baselinesByTool
     * @param Closure(BaselineParserInterface, string): ?ToolDebtSummary $parsePath
     */
    private function collect(array $baselinesByTool, Closure $parsePath): ?DebtSummary
    {
        $tools = [];
        foreach ($baselinesByTool as $toolSlug => $paths) {
            $summary = $this->collectTool($toolSlug, $paths, $parsePath);
            if ($summary !== null) {
                $tools[$toolSlug] = $summary;
            }
        }

        if ($tools === []) {
            return null;
        }

        ksort($tools);

        return new DebtSummary(tools: $tools);
    }

    /**
     * @param list<string>                                               $paths
     * @param Closure(BaselineParserInterface, string): ?ToolDebtSummary $parsePath
     */
    private function collectTool(string $toolSlug, array $paths, Closure $parsePath): ?ToolDebtSummary
    {
        if ($paths === []) {
            return null;
        }

        $parser = $this->parserFor($toolSlug);
        $combined = null;

        foreach ($paths as $path) {
            $parsed = $parsePath($parser, $path);
            if ($parsed === null) {
                continue;
            }

            $combined = $combined === null ? $parsed : $combined->add($parsed);
        }

        return $combined;
    }

    private function parserFor(string $toolSlug): BaselineParserInterface
    {
        return $this->parsersBySlug[$toolSlug]
            ?? throw new InvalidArgumentException(sprintf('No baseline parser registered for tool "%s".', $toolSlug));
    }
}
