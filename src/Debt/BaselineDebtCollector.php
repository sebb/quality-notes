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
        $tools = [];
        foreach ($baselinesByTool as $toolSlug => $paths) {
            $summary = $this->collectToolFromFiles($toolSlug, $paths, $workspaceRoot);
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
     * @param array<string, list<string>> $baselinesByTool
     * @param Closure(string): ?string    $contentLoader
     */
    public function collectFromLoader(array $baselinesByTool, Closure $contentLoader): ?DebtSummary
    {
        $tools = [];
        foreach ($baselinesByTool as $toolSlug => $paths) {
            $summary = $this->collectToolFromLoader($toolSlug, $paths, $contentLoader);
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
     * @param list<string> $paths
     */
    private function collectToolFromFiles(string $toolSlug, array $paths, ?string $workspaceRoot): ?ToolDebtSummary
    {
        if ($paths === []) {
            return null;
        }

        $parser = $this->parserFor($toolSlug);
        $combined = null;

        foreach ($paths as $path) {
            $parsed = $parser->parseFile($path, $workspaceRoot);
            $combined = $combined === null ? $parsed : $combined->add($parsed);
        }

        return $combined;
    }

    /**
     * @param list<string>             $paths
     * @param Closure(string): ?string $contentLoader
     */
    private function collectToolFromLoader(string $toolSlug, array $paths, Closure $contentLoader): ?ToolDebtSummary
    {
        if ($paths === []) {
            return null;
        }

        $parser = $this->parserFor($toolSlug);
        $combined = null;

        foreach ($paths as $path) {
            $content = $contentLoader($path);
            if ($content === null) {
                continue;
            }

            $parsed = $parser->parseContent($content, $path, $contentLoader);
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
