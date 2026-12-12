<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Support;

final readonly class CloverXmlBuilder
{
    public static function simple(
        string $rootDir,
        int $statements,
        int $covered,
        string $relativeFile = 'Sample.php',
        string $className = 'Sample',
        ?string $namespace = null,
    ): string {
        $filePath = self::buildFilePath($rootDir, $relativeFile);
        $escapedFile = self::escapeXml($filePath);
        $escapedClass = self::escapeXml($className);
        $escapedNamespace = self::escapeXml($namespace ?? 'global');

        return sprintf(
            '<?xml version="1.0" encoding="UTF-8"?><coverage generated="1"><project timestamp="1"><file name="%s"><class name="%s" namespace="%s"><metrics complexity="1" methods="1" coveredmethods="1" conditionals="0" coveredconditionals="0" statements="%d" coveredstatements="%d" elements="%d" coveredelements="%d"/></class><metrics loc="10" ncloc="10" classes="1" methods="1" coveredmethods="1" conditionals="0" coveredconditionals="0" statements="%d" coveredstatements="%d" elements="%d" coveredelements="%d"/></file><metrics files="1" loc="10" ncloc="10" classes="1" methods="1" coveredmethods="1" conditionals="0" coveredconditionals="0" statements="%d" coveredstatements="%d" elements="%d" coveredelements="%d"/></project></coverage>',
            $escapedFile,
            $escapedClass,
            $escapedNamespace,
            $statements,
            $covered,
            $statements,
            $covered,
            $statements,
            $covered,
            $statements,
            $covered,
            $statements,
            $covered,
            $statements,
            $covered,
        );
    }

    public static function withCrap(
        string $rootDir,
        int $statements,
        int $covered,
        float $crap,
        string $relativeFile = 'src/Worker.php',
        string $className = 'App\\Worker',
        ?string $namespace = 'App',
        string $methodName = 'run',
        int $line = 7,
        int $complexity = 4,
    ): string {
        $filePath = self::buildFilePath($rootDir, $relativeFile);
        $escapedFile = self::escapeXml($filePath);
        $escapedClass = self::escapeXml($className);
        $escapedNamespace = self::escapeXml($namespace ?? 'global');
        $escapedMethod = self::escapeXml($methodName);
        $formattedCrap = sprintf('%.2F', $crap);

        return sprintf(
            '<?xml version="1.0" encoding="UTF-8"?><coverage generated="1700000000"><project timestamp="1700000000"><file name="%s"><class name="%s" namespace="%s"><metrics complexity="%d" methods="1" coveredmethods="0" conditionals="0" coveredconditionals="0" statements="%d" coveredstatements="%d" elements="%d" coveredelements="%d"/></class><line num="%d" type="method" name="%s" complexity="%d" crap="%s" count="1"/><metrics loc="10" ncloc="10" classes="1" methods="1" coveredmethods="0" conditionals="0" coveredconditionals="0" statements="%d" coveredstatements="%d" elements="%d" coveredelements="%d"/></file><metrics files="1" loc="10" ncloc="10" classes="1" methods="1" coveredmethods="0" conditionals="0" coveredconditionals="0" statements="%d" coveredstatements="%d" elements="%d" coveredelements="%d"/></project></coverage>',
            $escapedFile,
            $escapedClass,
            $escapedNamespace,
            $complexity,
            $statements,
            $covered,
            $statements,
            $covered,
            $line,
            $escapedMethod,
            $complexity,
            $formattedCrap,
            $statements,
            $covered,
            $statements,
            $covered,
            $statements,
            $covered,
            $statements,
            $covered,
        );
    }

    private static function buildFilePath(string $rootDir, string $relativeFile): string
    {
        $normalizedRoot = rtrim(str_replace('\\', '/', $rootDir), '/');
        $normalizedFile = ltrim(str_replace('\\', '/', $relativeFile), '/');

        return $normalizedRoot !== '' ? $normalizedRoot . '/' . $normalizedFile : $normalizedFile;
    }

    private static function escapeXml(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
