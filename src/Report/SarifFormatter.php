<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Report;

use Sebb\QualityNotes\Diff\QualityDiff;

final readonly class SarifFormatter
{
    private const string SCHEMA = 'https://json.schemastore.org/sarif-2.1.0.json';
    private const string VERSION = '2.1.0';
    private const string TOOL_NAME = 'quality-notes';
    private const string INFORMATION_URI = 'https://github.com/sebb/quality-notes';

    public function __construct(
        private CodeQualityFindingCollector $collector,
    ) {
    }

    public function format(QualityDiff $diff, float $newFileCoverageThreshold = 0.0): CodeQualityReport
    {
        $collection = $this->collector->collect($diff, $newFileCoverageThreshold);

        $payload = [
            '$schema' => self::SCHEMA,
            'version' => self::VERSION,
            'runs' => [
                [
                    'tool' => [
                        'driver' => [
                            'name' => self::TOOL_NAME,
                            'informationUri' => self::INFORMATION_URI,
                            'rules' => $this->buildRules($collection->findings),
                        ],
                    ],
                    'results' => array_map($this->buildResult(...), $collection->findings),
                ],
            ],
        ];

        return new CodeQualityReport(
            json: json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n",
            skippedNonRelativePaths: $collection->skippedNonRelativePaths,
        );
    }

    public static function mapSeverity(CodeQualitySeverity $severity): string
    {
        return match ($severity) {
            CodeQualitySeverity::Critical, CodeQualitySeverity::Blocker => 'error',
            CodeQualitySeverity::Major => 'warning',
            CodeQualitySeverity::Minor, CodeQualitySeverity::Info => 'note',
        };
    }

    public static function encodeArtifactUri(string $path): string
    {
        return implode('/', array_map(rawurlencode(...), explode('/', $path)));
    }

    /**
     * @param list<CodeQualityFinding> $findings
     *
     * @return list<array{id: string, shortDescription: array{text: string}}>
     */
    private function buildRules(array $findings): array
    {
        /** @var array<string, string> $rulesById */
        $rulesById = [];
        foreach ($findings as $finding) {
            $rulesById[$finding->checkName] ??= $finding->title;
        }

        ksort($rulesById);

        $rules = [];
        foreach ($rulesById as $id => $title) {
            $rules[] = [
                'id' => $id,
                'shortDescription' => [
                    'text' => $title,
                ],
            ];
        }

        return $rules;
    }

    /**
     * @return array{
     *     ruleId: string,
     *     level: string,
     *     message: array{text: string},
     *     locations: list<array{
     *         physicalLocation: array{
     *             artifactLocation: array{uri: string},
     *             region: array{startLine: int}
     *         }
     *     }>,
     *     partialFingerprints: array{primaryLocationLineHash: string}
     * }
     */
    private function buildResult(CodeQualityFinding $finding): array
    {
        return [
            'ruleId' => $finding->checkName,
            'level' => self::mapSeverity($finding->severity),
            'message' => [
                'text' => $finding->description,
            ],
            'locations' => [
                [
                    'physicalLocation' => [
                        'artifactLocation' => [
                            'uri' => self::encodeArtifactUri($finding->path),
                        ],
                        'region' => [
                            'startLine' => $finding->line,
                        ],
                    ],
                ],
            ],
            'partialFingerprints' => [
                'primaryLocationLineHash' => $finding->fingerprint,
            ],
        ];
    }
}
