<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Config;

use Sebb\QualityNotes\Diff\QualityGates;
use Sebb\QualityNotes\Git\BaselineResolutionStrategy;
use Sebb\QualityNotes\Git\GitNotesStorage;
use Sebb\QualityNotes\Support\PathHelper;

final readonly class ProjectConfig
{
    public const string DEFAULT_FILENAME = 'quality-notes.json';

    /**
     * @param ?list<string>               $source
     * @param array<string, list<string>> $baselines
     */
    public function __construct(
        public ?string $clover = null,
        public ?string $cloverRoot = null,
        public ?array $source = null,
        public array $baselines = [],
        public ?string $ref = null,
        public ?string $remote = null,
        public ?string $baseBranch = null,
        public ?BaselineResolutionStrategy $strategy = null,
        public ?string $gitlabCodequality = null,
        public ?string $sarif = null,
        public ?string $markdownOut = null,
        public QualityGates $gates = new QualityGates(),
        public ?string $baseDirectory = null,
    ) {
    }

    public function resolveClover(?string $cliClover): ?string
    {
        return $cliClover ?? $this->resolveRelativeToBase($this->clover);
    }

    public function resolveCloverRoot(?string $cliCloverRoot): ?string
    {
        return $cliCloverRoot ?? $this->cloverRoot;
    }

    public function resolveBackfillClover(?string $cliClover): string
    {
        return $cliClover ?? $this->clover ?? 'coverage.xml';
    }

    /**
     * @param list<string> $cliSource
     *
     * @return list<string>
     */
    public function resolveSource(array $cliSource): array
    {
        return $this->resolvePathList($cliSource, $this->source);
    }

    /**
     * @param array<string, list<string>> $cliBaselinesByTool
     *
     * @return array<string, list<string>>
     */
    public function resolveBaselines(array $cliBaselinesByTool): array
    {
        $toolSlugs = array_values(array_unique([...array_keys($this->baselines), ...array_keys($cliBaselinesByTool)]));
        sort($toolSlugs);

        $resolved = [];
        foreach ($toolSlugs as $toolSlug) {
            $paths = $this->resolvePathList($cliBaselinesByTool[$toolSlug] ?? [], $this->baselines[$toolSlug] ?? null);
            if ($paths !== []) {
                $resolved[$toolSlug] = $paths;
            }
        }

        return $resolved;
    }

    /**
     * @param list<string>  $cliPaths
     * @param ?list<string> $configuredPaths
     *
     * @return list<string>
     */
    private function resolvePathList(array $cliPaths, ?array $configuredPaths): array
    {
        if ($cliPaths !== []) {
            return $cliPaths;
        }

        if ($configuredPaths === null) {
            return [];
        }

        return array_map(
            fn (string $entry): string => $this->resolveRelativeToBase($entry) ?? $entry,
            $configuredPaths,
        );
    }

    public function resolveRef(?string $cliRef): string
    {
        return $cliRef ?? $this->ref ?? GitNotesStorage::DEFAULT_NOTES_REF;
    }

    public function resolveRemote(?string $cliRemote): string
    {
        return $cliRemote ?? $this->remote ?? 'origin';
    }

    public function resolveBaseBranch(?string $cliBaseBranch): ?string
    {
        return $cliBaseBranch ?? $this->baseBranch;
    }

    public function resolveCompareBase(?string $cliBase, string $effectiveRemote): string
    {
        return $cliBase ?? sprintf('%s/%s', $effectiveRemote, $this->baseBranch ?? 'main');
    }

    public function resolveStrategy(?BaselineResolutionStrategy $cliStrategy): BaselineResolutionStrategy
    {
        return $cliStrategy ?? $this->strategy ?? BaselineResolutionStrategy::MergeBase;
    }

    public function resolveGitlabCodequality(?string $cliPath): ?string
    {
        return $cliPath ?? $this->resolveRelativeToBase($this->gitlabCodequality);
    }

    public function resolveSarif(?string $cliPath): ?string
    {
        return $cliPath ?? $this->resolveRelativeToBase($this->sarif);
    }

    public function resolveMarkdownOut(?string $cliPath): ?string
    {
        return $cliPath ?? $this->resolveRelativeToBase($this->markdownOut);
    }

    public function resolveGates(QualityGates $cliGates): QualityGates
    {
        return new QualityGates(
            failUnder: $this->resolveFloat($cliGates->failUnder, $this->gates->failUnder),
            maxDrop: $this->resolveFloat($cliGates->maxDrop, $this->gates->maxDrop),
            maxCrap: $this->resolveFloat($cliGates->maxCrap, $this->gates->maxCrap),
            maxCrapIncrease: $this->resolveFloat($cliGates->maxCrapIncrease, $this->gates->maxCrapIncrease),
            maxCognitiveComplexity: $this->resolveInt($cliGates->maxCognitiveComplexity, $this->gates->maxCognitiveComplexity),
            maxComplexityIncrease: $this->resolveInt($cliGates->maxComplexityIncrease, $this->gates->maxComplexityIncrease),
            maxCyclomaticComplexity: $this->resolveInt($cliGates->maxCyclomaticComplexity, $this->gates->maxCyclomaticComplexity),
            maxCyclomaticIncrease: $this->resolveInt($cliGates->maxCyclomaticIncrease, $this->gates->maxCyclomaticIncrease),
            minTypeCoverage: $this->resolveFloat($cliGates->minTypeCoverage, $this->gates->minTypeCoverage),
            maxTypeCoverageDrop: $this->resolveFloat($cliGates->maxTypeCoverageDrop, $this->gates->maxTypeCoverageDrop),
            newFileCoverageThreshold: $this->resolveFloat($cliGates->newFileCoverageThreshold, $this->gates->newFileCoverageThreshold),
            maxMixedTypes: $this->resolveInt($cliGates->maxMixedTypes, $this->gates->maxMixedTypes),
            maxMixedTypesIncrease: $this->resolveInt($cliGates->maxMixedTypesIncrease, $this->gates->maxMixedTypesIncrease),
            maxDebt: $this->resolveInt($cliGates->maxDebt, $this->gates->maxDebt),
            maxDebtIncrease: $this->resolveInt($cliGates->maxDebtIncrease, $this->gates->maxDebtIncrease),
        );
    }

    private function resolveFloat(?float $cli, ?float $config): ?float
    {
        return $cli ?? $config;
    }

    private function resolveInt(?int $cli, ?int $config): ?int
    {
        return $cli ?? $config;
    }

    private function resolveRelativeToBase(?string $path): ?string
    {
        if ($path === null) {
            return null;
        }

        if ($this->baseDirectory === null || PathHelper::isAbsolute($path)) {
            return $path;
        }

        return rtrim($this->baseDirectory, '/\\') . '/' . $path;
    }
}
