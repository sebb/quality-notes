<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Config;

use InvalidArgumentException;
use JsonException;
use Sebb\QualityNotes\Diff\QualityGates;
use Sebb\QualityNotes\Git\BaselineResolutionStrategy;
use Sebb\QualityNotes\Git\GitNotesStorage;
use Sebb\QualityNotes\Support\PathHelper;
use stdClass;
use Throwable;

final readonly class ProjectConfigLoader
{
    /** @var array<string, string> */
    private const array BASELINE_CONFIG_KEYS = [
        'phpstanBaseline' => 'phpstan',
        'psalmBaseline' => 'psalm',
        'deptracBaseline' => 'deptrac',
    ];

    /** @var list<string> */
    private const array ALLOWED_TOP_LEVEL_KEYS = [
        '$schema',
        'clover',
        'cloverRoot',
        'source',
        'phpstanBaseline',
        'psalmBaseline',
        'deptracBaseline',
        'ref',
        'remote',
        'baseBranch',
        'strategy',
        'gitlabCodequality',
        'sarif',
        'markdownOut',
        'gates',
    ];

    /** @var list<string> */
    private const array ALLOWED_GATE_KEYS = [
        'failUnder',
        'maxDrop',
        'maxCrap',
        'maxCrapIncrease',
        'maxCognitiveComplexity',
        'maxComplexityIncrease',
        'maxCyclomaticComplexity',
        'maxCyclomaticIncrease',
        'minTypeCoverage',
        'maxTypeCoverageDrop',
        'newFileCoverageThreshold',
        'maxMixedTypes',
        'maxMixedTypesIncrease',
        'maxDebt',
        'maxDebtIncrease',
    ];

    public function loadForStorage(
        ?string $explicitPath,
        GitNotesStorage $storage,
        ?string $fallbackWorkspaceRoot = null,
    ): ProjectConfig {
        try {
            $searchRoot = $storage->getRepositoryRoot();
        } catch (Throwable) {
            $searchRoot = $fallbackWorkspaceRoot;
        }

        return $this->load($explicitPath, $searchRoot);
    }

    public function load(?string $explicitPath = null, ?string $workspaceRoot = null): ProjectConfig
    {
        $configPath = $this->resolveConfigPath($explicitPath, $workspaceRoot);
        if ($configPath === null) {
            return new ProjectConfig();
        }

        $data = $this->decodeConfigFile($configPath);
        $this->assertAllowedKeys($data, self::ALLOWED_TOP_LEVEL_KEYS, $configPath, 'configuration');

        $gatesData = $data['gates'] ?? null;
        $gates = $gatesData === null
            ? new QualityGates()
            : $this->parseGates($gatesData, $configPath);

        $realPath = realpath($configPath);

        return new ProjectConfig(
            clover: $this->parseOptionalString($data, 'clover', $configPath),
            cloverRoot: $this->parseNullableAbsolutePath($data['cloverRoot'] ?? null, 'cloverRoot', $configPath),
            source: $this->parseSource($data['source'] ?? null, $configPath),
            baselines: $this->parseBaselines($data, $configPath),
            ref: $this->parseOptionalString($data, 'ref', $configPath),
            remote: $this->parseOptionalString($data, 'remote', $configPath),
            baseBranch: $this->parseOptionalString($data, 'baseBranch', $configPath),
            strategy: $this->parseStrategy($data['strategy'] ?? null, $configPath),
            gitlabCodequality: $this->parseOptionalString($data, 'gitlabCodequality', $configPath),
            sarif: $this->parseOptionalString($data, 'sarif', $configPath),
            markdownOut: $this->parseOptionalString($data, 'markdownOut', $configPath),
            gates: $gates,
            baseDirectory: dirname($realPath !== false ? $realPath : $configPath),
        );
    }

    private function resolveConfigPath(?string $explicitPath, ?string $workspaceRoot): ?string
    {
        if ($explicitPath !== null) {
            $candidate = $explicitPath;
            if (!PathHelper::isAbsolute($candidate) && !is_file($candidate) && $workspaceRoot !== null) {
                $candidate = rtrim($workspaceRoot, '/\\') . '/' . $candidate;
            }

            if (!is_file($candidate)) {
                throw new InvalidArgumentException(sprintf('Configuration file "%s" does not exist or is not readable.', $explicitPath));
            }

            return $candidate;
        }

        $searchRoot = $workspaceRoot ?? (getcwd() ?: '.');
        $candidate = rtrim($searchRoot, '/\\') . '/' . ProjectConfig::DEFAULT_FILENAME;

        return is_file($candidate) ? $candidate : null;
    }

    /**
     * @return array<mixed, mixed>
     */
    private function decodeConfigFile(string $configPath): array
    {
        $raw = @file_get_contents($configPath);
        if ($raw === false) {
            throw new InvalidArgumentException(sprintf('Configuration file "%s" is not readable.', $configPath));
        }

        try {
            $decoded = json_decode($raw, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidArgumentException(sprintf('Invalid JSON in configuration file "%s": %s', $configPath, $e->getMessage()), 0, $e);
        }

        if (!$decoded instanceof stdClass) {
            throw new InvalidArgumentException(sprintf('Configuration file "%s" must contain a JSON object at the root.', $configPath));
        }

        return get_object_vars($decoded);
    }

    /**
     * @param array<mixed, mixed> $data
     * @param list<string>        $allowedKeys
     */
    private function assertAllowedKeys(array $data, array $allowedKeys, string $configPath, string $section): void
    {
        foreach (array_keys($data) as $key) {
            if (!in_array($key, $allowedKeys, true)) {
                throw new InvalidArgumentException(sprintf('Unknown key "%s" in %s (%s).', (string) $key, $section, $configPath));
            }
        }
    }

    private function parseNullableAbsolutePath(mixed $value, string $key, string $configPath): ?string
    {
        $raw = $this->parseNullableString($value, $key, $configPath);
        if ($raw !== null && !PathHelper::isAbsolute($raw)) {
            throw new InvalidArgumentException(sprintf('Configuration key "%s" in "%s" must be an absolute path.', $key, $configPath));
        }

        return $raw;
    }

    private function parseNullableString(mixed $value, string $key, string $configPath): ?string
    {
        if ($value === null) {
            return null;
        }

        if (!is_string($value) || trim($value) === '') {
            throw new InvalidArgumentException(sprintf('Configuration key "%s" in "%s" must be a non-empty string.', $key, $configPath));
        }

        return $value;
    }

    /**
     * @param array<mixed, mixed> $data
     */
    private function parseOptionalString(array $data, string $key, string $configPath): ?string
    {
        return $this->parseNullableString($data[$key] ?? null, $key, $configPath);
    }

    /**
     * @return ?list<string>
     */
    private function parseSource(mixed $value, string $configPath): ?array
    {
        if ($value === null) {
            return null;
        }

        if (!is_array($value) || $value === [] || !array_is_list($value)) {
            throw new InvalidArgumentException(sprintf('Configuration key "source" in "%s" must be a non-empty array of strings.', $configPath));
        }

        return $this->parseNonEmptyStringList($value, 'source', $configPath);
    }

    /**
     * @param array<mixed, mixed> $data
     *
     * @return array<string, list<string>>
     */
    private function parseBaselines(array $data, string $configPath): array
    {
        $baselines = [];
        foreach (self::BASELINE_CONFIG_KEYS as $configKey => $toolSlug) {
            $parsed = $this->parseStringOrStringList($data, $configKey, $configPath);
            if ($parsed !== null) {
                $baselines[$toolSlug] = $parsed;
            }
        }

        return $baselines;
    }

    /**
     * @param array<mixed, mixed> $data
     *
     * @return ?list<string>
     */
    private function parseStringOrStringList(array $data, string $key, string $configPath): ?array
    {
        $value = $data[$key] ?? null;
        if ($value === null) {
            return null;
        }

        if (is_string($value)) {
            if (trim($value) === '') {
                throw new InvalidArgumentException(sprintf('Configuration key "%s" in "%s" must be a non-empty string or a non-empty array of strings.', $key, $configPath));
            }

            return [$value];
        }

        if (!is_array($value) || $value === [] || !array_is_list($value)) {
            throw new InvalidArgumentException(sprintf('Configuration key "%s" in "%s" must be a non-empty string or a non-empty array of strings.', $key, $configPath));
        }

        return $this->parseNonEmptyStringList($value, $key, $configPath);
    }

    /**
     * @param list<mixed> $values
     *
     * @return list<string>
     */
    private function parseNonEmptyStringList(array $values, string $key, string $configPath): array
    {
        $entries = [];
        foreach ($values as $entry) {
            if (!is_string($entry) || trim($entry) === '') {
                throw new InvalidArgumentException(sprintf('Configuration key "%s" in "%s" must contain only non-empty strings.', $key, $configPath));
            }
            $entries[] = $entry;
        }

        return $entries;
    }

    private function parseStrategy(mixed $value, string $configPath): ?BaselineResolutionStrategy
    {
        $raw = $this->parseNullableString($value, 'strategy', $configPath);
        if ($raw === null) {
            return null;
        }

        $strategy = BaselineResolutionStrategy::tryFrom($raw);
        if ($strategy === null) {
            throw new InvalidArgumentException(sprintf('Configuration key "strategy" in "%s" must be "merge-base" or "direct".', $configPath));
        }

        return $strategy;
    }

    private function parseGates(mixed $value, string $configPath): QualityGates
    {
        if (!$value instanceof stdClass) {
            throw new InvalidArgumentException(sprintf('Configuration key "gates" in "%s" must be a JSON object.', $configPath));
        }

        $vars = get_object_vars($value);
        $this->assertAllowedKeys($vars, self::ALLOWED_GATE_KEYS, $configPath, 'gates');

        return new QualityGates(
            failUnder: $this->parsePercentage($vars['failUnder'] ?? null, 'gates.failUnder', $configPath),
            maxDrop: $this->parsePercentage($vars['maxDrop'] ?? null, 'gates.maxDrop', $configPath),
            maxCrap: $this->parseNonNegativeFloat($vars['maxCrap'] ?? null, 'gates.maxCrap', $configPath),
            maxCrapIncrease: $this->parseNonNegativeFloat($vars['maxCrapIncrease'] ?? null, 'gates.maxCrapIncrease', $configPath),
            maxCognitiveComplexity: $this->parseNonNegativeInt($vars['maxCognitiveComplexity'] ?? null, 'gates.maxCognitiveComplexity', $configPath),
            maxComplexityIncrease: $this->parseNonNegativeInt($vars['maxComplexityIncrease'] ?? null, 'gates.maxComplexityIncrease', $configPath),
            maxCyclomaticComplexity: $this->parseNonNegativeInt($vars['maxCyclomaticComplexity'] ?? null, 'gates.maxCyclomaticComplexity', $configPath),
            maxCyclomaticIncrease: $this->parseNonNegativeInt($vars['maxCyclomaticIncrease'] ?? null, 'gates.maxCyclomaticIncrease', $configPath),
            minTypeCoverage: $this->parsePercentage($vars['minTypeCoverage'] ?? null, 'gates.minTypeCoverage', $configPath),
            maxTypeCoverageDrop: $this->parsePercentage($vars['maxTypeCoverageDrop'] ?? null, 'gates.maxTypeCoverageDrop', $configPath),
            newFileCoverageThreshold: $this->parsePercentage($vars['newFileCoverageThreshold'] ?? null, 'gates.newFileCoverageThreshold', $configPath),
            maxMixedTypes: $this->parseNonNegativeInt($vars['maxMixedTypes'] ?? null, 'gates.maxMixedTypes', $configPath),
            maxMixedTypesIncrease: $this->parseNonNegativeInt($vars['maxMixedTypesIncrease'] ?? null, 'gates.maxMixedTypesIncrease', $configPath),
            maxDebt: $this->parseNonNegativeInt($vars['maxDebt'] ?? null, 'gates.maxDebt', $configPath),
            maxDebtIncrease: $this->parseNonNegativeInt($vars['maxDebtIncrease'] ?? null, 'gates.maxDebtIncrease', $configPath),
        );
    }

    private function parsePercentage(mixed $value, string $key, string $configPath): ?float
    {
        if ($value === null) {
            return null;
        }

        if (!is_int($value) && !is_float($value)) {
            throw new InvalidArgumentException(sprintf('Configuration key "%s" in "%s" must be a number between 0 and 100.', $key, $configPath));
        }

        $float = (float) $value;
        if ($float < 0.0 || $float > 100.0) {
            throw new InvalidArgumentException(sprintf('Configuration key "%s" in "%s" must be between 0 and 100.', $key, $configPath));
        }

        return $float;
    }

    private function parseNonNegativeFloat(mixed $value, string $key, string $configPath): ?float
    {
        if ($value === null) {
            return null;
        }

        if (!is_int($value) && !is_float($value)) {
            throw new InvalidArgumentException(sprintf('Configuration key "%s" in "%s" must be a non-negative number.', $key, $configPath));
        }

        $float = (float) $value;
        if ($float < 0.0) {
            throw new InvalidArgumentException(sprintf('Configuration key "%s" in "%s" must be greater than or equal to 0.', $key, $configPath));
        }

        return $float;
    }

    private function parseNonNegativeInt(mixed $value, string $key, string $configPath): ?int
    {
        if ($value === null) {
            return null;
        }

        if (!is_int($value) || $value < 0) {
            throw new InvalidArgumentException(sprintf('Configuration key "%s" in "%s" must be a non-negative integer.', $key, $configPath));
        }

        return $value;
    }
}
