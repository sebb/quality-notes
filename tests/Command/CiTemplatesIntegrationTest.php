<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Command;

use PHPUnit\Framework\TestCase;
use Sebb\QualityNotes\Tests\Support\CloverXmlBuilder;
use Sebb\QualityNotes\Tests\Support\EnvGuard;
use Sebb\QualityNotes\Tests\Support\GitRepository;
use Sebb\QualityNotes\Tests\Support\TestContainerFactory;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Process\Process;

final class CiTemplatesIntegrationTest extends TestCase
{
    private GitRepository $git;
    private EnvGuard $env;

    protected function setUp(): void
    {
        $this->git = GitRepository::create('quality-notes-ci-templates', withRemote: true);
        $this->env = new EnvGuard();
        $this->env->set([
            'GITLAB_CI' => null,
            'GITHUB_ACTIONS' => null,
        ]);
    }

    protected function tearDown(): void
    {
        $this->env->restore();
        $this->git->cleanup();
    }

    public function testActionYmlLeavesStrategyRefRemoteEmptySoConfigValuesApply(): void
    {
        $actionYml = file_get_contents(dirname(__DIR__, 2) . '/action.yml');
        self::assertIsString($actionYml);
        self::assertMatchesRegularExpression('/^\s+strategy:\n\s+description:.*\n\s+required: false\n\s+default: \'\'/m', $actionYml);
        self::assertMatchesRegularExpression('/^\s+ref:\n\s+description:.*\n\s+required: false\n\s+default: \'\'/m', $actionYml);
        self::assertMatchesRegularExpression('/^\s+remote:\n\s+description:.*\n\s+required: false\n\s+default: \'\'/m', $actionYml);
        self::assertStringContainsString('if [ -n "$STRATEGY" ]; then', $actionYml);
        self::assertStringContainsString('if [ -n "$NOTES_REF" ]; then', $actionYml);
        self::assertStringContainsString('if [ -n "$REMOTE" ]; then', $actionYml);

        $this->git->commitFile('Sample.php', "<?php\nfinal class Sample {}\n", 'Add Sample');
        $this->git->runGit(['push', '-u', 'origin', 'main']);

        $clover = $this->git->repoDir . '/coverage.xml';
        file_put_contents($clover, CloverXmlBuilder::simple($this->git->repoDir, 100, 90));
        $configFile = $this->git->repoDir . '/custom.json';
        file_put_contents($configFile, json_encode([
            'clover' => 'coverage.xml',
            'ref' => 'action-custom-ref',
            'strategy' => 'direct',
        ], JSON_THROW_ON_ERROR));

        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        $ciTester = TestContainerFactory::createCommandTester('ci', $storage);
        self::assertSame(Command::SUCCESS, $ciTester->execute([
            '--config' => $configFile,
            '--workspace' => $this->git->repoDir,
            '--mode' => 'record',
            '--no-fetch' => true,
            '--no-push' => true,
        ]));

        self::assertNotNull($storage->readNote('HEAD', 'action-custom-ref'));
        self::assertNull($storage->readNote('HEAD', 'quality'));
    }

    public function testCiStripsForeignCloverRootForGitLabCodeQualityAndActionYmlExposesInput(): void
    {
        $actionYml = file_get_contents(dirname(__DIR__, 2) . '/action.yml');
        self::assertIsString($actionYml);
        self::assertMatchesRegularExpression('/^\s+clover-root:\n\s+description:.*\n\s+required: false\n\s+default: \'\'/m', $actionYml);
        self::assertStringContainsString('if [ -n "$CLOVER_ROOT" ]; then', $actionYml);
        self::assertMatchesRegularExpression('/^\s+psalm-baseline:\n\s+description:.*\n\s+required: false\n\s+default: \'\'/m', $actionYml);
        self::assertStringContainsString('PSALM_BASELINE_INPUT: ${{ inputs.psalm-baseline }}', $actionYml);
        self::assertStringContainsString('append_split_options --psalm-baseline "${PSALM_BASELINE_INPUT:-}"', $actionYml);
        self::assertMatchesRegularExpression('/^\s+deptrac-baseline:\n\s+description:.*\n\s+required: false\n\s+default: \'\'/m', $actionYml);
        self::assertStringContainsString('DEPTRAC_BASELINE_INPUT: ${{ inputs.deptrac-baseline }}', $actionYml);
        self::assertStringContainsString('append_split_options --deptrac-baseline "${DEPTRAC_BASELINE_INPUT:-}"', $actionYml);
        self::assertMatchesRegularExpression('/^\s+markdown-out:\n\s+description:.*\n\s+required: false\n\s+default: \'\'/m', $actionYml);
        self::assertStringContainsString('MARKDOWN_OUT: ${{ inputs.markdown-out }}', $actionYml);
        self::assertStringContainsString('ARGS+=(--markdown-out="$MARKDOWN_OUT")', $actionYml);
        self::assertMatchesRegularExpression('/^\s+max-cyclomatic-complexity:\n\s+description:.*\n\s+required: false\n\s+default: \'\'/m', $actionYml);
        self::assertStringContainsString('MAX_CYCLOMATIC_COMPLEXITY: ${{ inputs.max-cyclomatic-complexity }}', $actionYml);
        self::assertMatchesRegularExpression('/^\s+max-cyclomatic-increase:\n\s+description:.*\n\s+required: false\n\s+default: \'\'/m', $actionYml);
        self::assertStringContainsString('MAX_CYCLOMATIC_INCREASE: ${{ inputs.max-cyclomatic-increase }}', $actionYml);
        self::assertMatchesRegularExpression('/^\s+max-crap-increase:\n\s+description:.*\n\s+required: false\n\s+default: \'\'/m', $actionYml);
        self::assertStringContainsString('MAX_CRAP_INCREASE: ${{ inputs.max-crap-increase }}', $actionYml);
        self::assertStringContainsString('set -euo pipefail', $actionYml);

        self::assertSame(
            1,
            preg_match('/id: quality-notes\n.*?run: \|\n(?P<script>(?: {8}.*(?:\n|\z)|\n)+)/s', $actionYml, $actionMatches),
        );
        $rawActionScript = $actionMatches['script'] ?? '';
        self::assertNotSame('', $rawActionScript);
        $actionScript = preg_replace('/^ {8}/m', '', $rawActionScript);
        self::assertIsString($actionScript);

        $stubActionPath = $this->git->rootDir . '/stub-action';
        mkdir($stubActionPath . '/bin', 0o777, true);
        $stubActionBin = <<<'SH'
#!/bin/sh
for arg in "$@"; do
  printf '%s\n' "$arg"
done
SH;
        file_put_contents($stubActionPath . '/bin/quality-notes', $stubActionBin);
        chmod($stubActionPath . '/bin/quality-notes', 0o755);

        mkdir($this->git->repoDir . '/app', 0o777, true);
        file_put_contents($this->git->repoDir . '/app/Foo.php', "<?php\n");

        $actionBaseEnv = [
            'GITHUB_ACTION_PATH' => $stubActionPath,
            'MODE' => 'compare',
            'CLOVER_FILE' => '',
            'CLOVER_ROOT' => '',
            'SOURCE_INPUT' => '',
            'PHPSTAN_BASELINE_INPUT' => '',
            'PSALM_BASELINE_INPUT' => '',
            'DEPTRAC_BASELINE_INPUT' => '',
            'CONFIG_FILE' => '',
            'BASE_BRANCH' => '',
            'STRATEGY' => '',
            'NOTES_REF' => '',
            'REMOTE' => '',
            'PUSH_NOTES' => 'false',
            'PR_COMMENT' => 'false',
            'GITHUB_ANNOTATIONS' => 'false',
            'SARIF_FILE' => '',
            'MARKDOWN_OUT' => '',
            'FAIL_UNDER' => '',
            'MAX_DROP' => '',
            'MAX_COGNITIVE_COMPLEXITY' => '',
            'MAX_COMPLEXITY_INCREASE' => '',
            'MAX_CYCLOMATIC_COMPLEXITY' => '',
            'MAX_CYCLOMATIC_INCREASE' => '',
            'MIN_TYPE_COVERAGE' => '',
            'MAX_TYPE_COVERAGE_DROP' => '',
            'MAX_MIXED_TYPES' => '',
            'MAX_MIXED_TYPES_INCREASE' => '',
            'MAX_DEBT' => '',
            'MAX_DEBT_INCREASE' => '',
            'MAX_CRAP' => '',
            'MAX_CRAP_INCREASE' => '',
            'NEW_FILE_COVERAGE_THRESHOLD' => '',
        ];

        $actionSplitProcess = new Process(['bash', '-c', $actionScript], $this->git->repoDir, [
            'SOURCE_INPUT' => "src, lib/my dir\napp/*",
            'PSALM_BASELINE_INPUT' => 'psalm-baseline.xml, build/psalm-extra.xml',
            'DEPTRAC_BASELINE_INPUT' => 'deptrac.baseline.yaml',
            'MARKDOWN_OUT' => 'quality-report.md',
        ] + $actionBaseEnv);
        $actionSplitProcess->mustRun();
        self::assertSame([
            'ci',
            '--mode=compare',
            '--provider=github',
            '--source=src',
            '--source=lib/my dir',
            '--source=app/*',
            '--psalm-baseline=psalm-baseline.xml',
            '--psalm-baseline=build/psalm-extra.xml',
            '--deptrac-baseline=deptrac.baseline.yaml',
            '--no-push',
            '--markdown-out=quality-report.md',
        ], explode("\n", trim($actionSplitProcess->getOutput(), "\n")));

        $actionEmptySplitProcess = new Process(['bash', '-c', $actionScript], $this->git->repoDir, [
            'SOURCE_INPUT' => ',',
            'PHPSTAN_BASELINE_INPUT' => " , \n ",
        ] + $actionBaseEnv);
        $actionEmptySplitProcess->mustRun();
        self::assertSame([
            'ci',
            '--mode=compare',
            '--provider=github',
            '--no-push',
        ], explode("\n", trim($actionEmptySplitProcess->getOutput(), "\n")));

        $actionGatesProcess = new Process(['bash', '-c', $actionScript], $this->git->repoDir, [
            'MAX_CYCLOMATIC_COMPLEXITY' => '20',
            'MAX_CYCLOMATIC_INCREASE' => '0',
            'MAX_CRAP_INCREASE' => '0',
        ] + $actionBaseEnv);
        $actionGatesProcess->mustRun();
        self::assertSame([
            'ci',
            '--mode=compare',
            '--provider=github',
            '--no-push',
            '--max-cyclomatic-complexity=20',
            '--max-cyclomatic-increase=0',
            '--max-crap-increase=0',
        ], explode("\n", trim($actionGatesProcess->getOutput(), "\n")));

        $this->git->commitFile('Sample.php', "<?php\nfinal class Sample {}\n", 'Add Sample');
        $this->git->runGit(['push', '-u', 'origin', 'main']);

        $this->git->runGit(['checkout', '-b', 'feat/ci-clover-root']);
        $foreignClover = $this->git->rootDir . '/ci-foreign-clover.xml';
        file_put_contents($foreignClover, <<<'XML'
        <?xml version="1.0" encoding="UTF-8"?>
        <coverage generated="1700000000">
          <project timestamp="1700000000">
            <file name="/app/Sample.php">
              <class name="Sample" namespace="global">
                <metrics statements="10" coveredstatements="0"/>
              </class>
              <line num="2" type="method" name="run" complexity="6" crap="42.0" count="0"/>
              <metrics statements="10" coveredstatements="0"/>
            </file>
            <metrics statements="10" coveredstatements="0"/>
          </project>
        </coverage>
        XML);

        $reportPath = $this->git->rootDir . '/ci-foreign-gl.json';
        $storage = TestContainerFactory::createStorage($this->git->repoDir);
        $ciTester = TestContainerFactory::createCommandTester('ci', $storage);
        $exitCode = $ciTester->execute([
            '--clover' => $foreignClover,
            '--workspace' => $this->git->repoDir,
            '--clover-root' => '/app',
            '--mode' => 'compare',
            '--no-fetch' => true,
            '--gitlab-codequality' => $reportPath,
        ], ['capture_stderr_separately' => true]);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertSame('', $ciTester->getErrorOutput());
        /** @var list<array{location: array{path: string}}> $decoded */
        $decoded = json_decode((string) file_get_contents($reportPath), true, 512, JSON_THROW_ON_ERROR);
        self::assertCount(1, $decoded);
        self::assertSame('Sample.php', $decoded[0]['location']['path']);
    }

    public function testDockerfileMatchesProductionRuntimeRequirements(): void
    {
        $dockerfile = file_get_contents(dirname(__DIR__, 2) . '/Dockerfile');
        self::assertIsString($dockerfile);
        self::assertStringContainsString('FROM php:8.4-cli-alpine', $dockerfile);
        self::assertStringContainsString('apk add --no-cache git ca-certificates', $dockerfile);
        self::assertStringContainsString("git config --system --add safe.directory '*'", $dockerfile);
        self::assertStringContainsString('memory_limit=-1', $dockerfile);
        self::assertStringContainsString('COPY --chmod=0755 build/quality-notes.phar /usr/local/bin/quality-notes', $dockerfile);
        self::assertStringContainsString('ENTRYPOINT ["quality-notes"]', $dockerfile);
    }

    public function testGitLabTemplateStructureAndPosixScriptArgumentForwarding(): void
    {
        $template = file_get_contents(dirname(__DIR__, 2) . '/templates/quality-notes.yml');
        self::assertIsString($template);
        self::assertStringContainsString("\n---\n", $template);
        self::assertStringContainsString("entrypoint: ['']", $template);
        self::assertStringContainsString("GIT_DEPTH: '0'", $template);
        self::assertStringContainsString("when: always\n    reports:\n      codequality: \$QN_GITLAB_CODEQUALITY", $template);
        self::assertStringContainsString('QN_MAX_CYCLOMATIC_COMPLEXITY: $[[ inputs.max_cyclomatic_complexity ]]', $template);
        self::assertStringContainsString('QN_MAX_CYCLOMATIC_INCREASE: $[[ inputs.max_cyclomatic_increase ]]', $template);
        self::assertStringContainsString('QN_MAX_CRAP_INCREASE: $[[ inputs.max_crap_increase ]]', $template);

        $emptyDefaultInputs = [
            'clover_file',
            'clover_root',
            'source',
            'phpstan_baseline',
            'psalm_baseline',
            'deptrac_baseline',
            'config',
            'base_branch',
            'strategy',
            'fail_under',
            'max_drop',
            'max_cognitive_complexity',
            'max_complexity_increase',
            'max_cyclomatic_complexity',
            'max_cyclomatic_increase',
            'min_type_coverage',
            'max_type_coverage_drop',
            'max_debt',
            'max_debt_increase',
            'max_crap',
            'max_crap_increase',
            'new_file_coverage_threshold',
            'ref',
            'remote',
            'markdown_out',
        ];

        foreach ($emptyDefaultInputs as $inputName) {
            self::assertMatchesRegularExpression(
                sprintf('/^\s+%s:\n\s+type: string\n\s+default: \'\'/m', preg_quote($inputName, '/')),
                $template,
            );
        }

        self::assertSame(
            1,
            preg_match('/script:\n\s+- \|\n(?P<script>(?:\s{6,}.*\n)+)\s+artifacts:/', $template, $matches),
        );
        $rawScript = $matches['script'] ?? '';
        self::assertNotSame('', $rawScript);
        $script = preg_replace('/^ {6}/m', '', $rawScript);
        self::assertIsString($script);

        $stubBinDir = $this->git->rootDir . '/stub-bin';
        mkdir($stubBinDir, 0o777, true);
        $stubScript = <<<'SH'
#!/bin/sh
for arg in "$@"; do
  printf '%s\n' "$arg"
done
SH;
        file_put_contents($stubBinDir . '/quality-notes', $stubScript);
        chmod($stubBinDir . '/quality-notes', 0o755);

        // Create matching files for app/* in repoDir to verify set -f prevents glob expansion.
        mkdir($this->git->repoDir . '/app', 0o777, true);
        file_put_contents($this->git->repoDir . '/app/Foo.php', "<?php\n");

        $baseEnv = [
            'PATH' => $stubBinDir . ':' . (getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin'),
        ];

        // 1. Minimal/default inputs
        self::assertSame([
            'ci',
            '--mode=auto',
            '--provider=gitlab',
            '--push',
            '--gitlab-codequality=gl-code-quality-report.json',
        ], $this->runPosixTemplateScript($script, $baseEnv + [
            'QN_MODE' => 'auto',
            'QN_CLOVER_FILE' => '',
            'QN_CLOVER_ROOT' => '',
            'QN_SOURCE' => '',
            'QN_PHPSTAN_BASELINE' => '',
            'QN_PSALM_BASELINE' => '',
            'QN_DEPTRAC_BASELINE' => '',
            'QN_CONFIG' => '',
            'QN_BASE_BRANCH' => '',
            'QN_STRATEGY' => '',
            'QN_FAIL_UNDER' => '',
            'QN_MAX_DROP' => '',
            'QN_MAX_COGNITIVE_COMPLEXITY' => '',
            'QN_MAX_COMPLEXITY_INCREASE' => '',
            'QN_MAX_CYCLOMATIC_COMPLEXITY' => '',
            'QN_MAX_CYCLOMATIC_INCREASE' => '',
            'QN_MIN_TYPE_COVERAGE' => '',
            'QN_MAX_TYPE_COVERAGE_DROP' => '',
            'QN_MAX_DEBT' => '',
            'QN_MAX_DEBT_INCREASE' => '',
            'QN_MAX_CRAP' => '',
            'QN_MAX_CRAP_INCREASE' => '',
            'QN_NEW_FILE_COVERAGE_THRESHOLD' => '',
            'QN_REF' => '',
            'QN_REMOTE' => '',
            'QN_PUSH' => 'true',
            'QN_MR_COMMENT' => 'false',
            'QN_GITLAB_CODEQUALITY' => 'gl-code-quality-report.json',
            'QN_MARKDOWN_OUT' => '',
        ]));

        // 2. Full inputs with comma + newline source paths (with spaces & globs)
        self::assertSame([
            'ci',
            '--mode=compare',
            '--provider=gitlab',
            '--strategy=direct',
            '--ref=custom-notes',
            '--remote=upstream',
            '--base-branch=develop',
            '--clover=coverage.xml',
            '--clover-root=/app',
            '--config=quality-notes.json',
            '--source=src',
            '--source=lib/my dir',
            '--source=app/*',
            '--phpstan-baseline=phpstan-baseline.neon',
            '--psalm-baseline=psalm-baseline.xml',
            '--psalm-baseline=build/psalm-extra.xml',
            '--deptrac-baseline=deptrac.baseline.yaml',
            '--no-push',
            '--comment',
            '--markdown-out=quality-report.md',
            '--gitlab-codequality=custom-gl.json',
            '--fail-under=80',
            '--max-drop=0',
            '--max-cognitive-complexity=15',
            '--max-complexity-increase=0',
            '--max-cyclomatic-complexity=20',
            '--max-cyclomatic-increase=0',
            '--min-type-coverage=95',
            '--max-type-coverage-drop=0',
            '--max-debt=25',
            '--max-debt-increase=0',
            '--max-crap=30',
            '--max-crap-increase=0',
            '--new-file-coverage-threshold=70',
        ], $this->runPosixTemplateScript($script, $baseEnv + [
            'QN_MODE' => 'compare',
            'QN_CLOVER_FILE' => 'coverage.xml',
            'QN_CLOVER_ROOT' => '/app',
            'QN_SOURCE' => "src, lib/my dir\napp/*",
            'QN_PHPSTAN_BASELINE' => 'phpstan-baseline.neon',
            'QN_PSALM_BASELINE' => 'psalm-baseline.xml, build/psalm-extra.xml',
            'QN_DEPTRAC_BASELINE' => 'deptrac.baseline.yaml',
            'QN_CONFIG' => 'quality-notes.json',
            'QN_BASE_BRANCH' => 'develop',
            'QN_STRATEGY' => 'direct',
            'QN_FAIL_UNDER' => '80',
            'QN_MAX_DROP' => '0',
            'QN_MAX_COGNITIVE_COMPLEXITY' => '15',
            'QN_MAX_COMPLEXITY_INCREASE' => '0',
            'QN_MAX_CYCLOMATIC_COMPLEXITY' => '20',
            'QN_MAX_CYCLOMATIC_INCREASE' => '0',
            'QN_MIN_TYPE_COVERAGE' => '95',
            'QN_MAX_TYPE_COVERAGE_DROP' => '0',
            'QN_MAX_DEBT' => '25',
            'QN_MAX_DEBT_INCREASE' => '0',
            'QN_MAX_CRAP' => '30',
            'QN_MAX_CRAP_INCREASE' => '0',
            'QN_NEW_FILE_COVERAGE_THRESHOLD' => '70',
            'QN_REF' => 'custom-notes',
            'QN_REMOTE' => 'upstream',
            'QN_PUSH' => 'false',
            'QN_MR_COMMENT' => 'true',
            'QN_GITLAB_CODEQUALITY' => 'custom-gl.json',
            'QN_MARKDOWN_OUT' => 'quality-report.md',
        ]));

        // 3. Record mode omits --gitlab-codequality and --markdown-out and creates an empty Code Quality JSON placeholder
        self::assertSame([
            'ci',
            '--mode=record',
            '--provider=gitlab',
            '--push',
        ], $this->runPosixTemplateScript($script, $baseEnv + [
            'QN_MODE' => 'record',
            'QN_CLOVER_FILE' => '',
            'QN_CLOVER_ROOT' => '',
            'QN_SOURCE' => '',
            'QN_PHPSTAN_BASELINE' => '',
            'QN_PSALM_BASELINE' => '',
            'QN_DEPTRAC_BASELINE' => '',
            'QN_CONFIG' => '',
            'QN_BASE_BRANCH' => '',
            'QN_STRATEGY' => '',
            'QN_FAIL_UNDER' => '',
            'QN_MAX_DROP' => '',
            'QN_MAX_COGNITIVE_COMPLEXITY' => '',
            'QN_MAX_COMPLEXITY_INCREASE' => '',
            'QN_MAX_CYCLOMATIC_COMPLEXITY' => '',
            'QN_MAX_CYCLOMATIC_INCREASE' => '',
            'QN_MIN_TYPE_COVERAGE' => '',
            'QN_MAX_TYPE_COVERAGE_DROP' => '',
            'QN_MAX_DEBT' => '',
            'QN_MAX_DEBT_INCREASE' => '',
            'QN_MAX_CRAP' => '',
            'QN_MAX_CRAP_INCREASE' => '',
            'QN_NEW_FILE_COVERAGE_THRESHOLD' => '',
            'QN_REF' => '',
            'QN_REMOTE' => '',
            'QN_PUSH' => 'true',
            'QN_MR_COMMENT' => 'false',
            'QN_GITLAB_CODEQUALITY' => 'reports/gl-code-quality-report.json',
            'QN_MARKDOWN_OUT' => 'quality-report.md',
        ]));

        self::assertFileExists($this->git->repoDir . '/reports/gl-code-quality-report.json');
        self::assertSame("[]\n", file_get_contents($this->git->repoDir . '/reports/gl-code-quality-report.json'));

        // 4. Empty gitlab_codequality omits --gitlab-codequality and writes no placeholder file
        self::assertSame([
            'ci',
            '--mode=compare',
            '--provider=gitlab',
            '--no-push',
        ], $this->runPosixTemplateScript($script, $baseEnv + [
            'QN_MODE' => 'compare',
            'QN_CLOVER_FILE' => '',
            'QN_CLOVER_ROOT' => '',
            'QN_SOURCE' => '',
            'QN_PHPSTAN_BASELINE' => '',
            'QN_PSALM_BASELINE' => '',
            'QN_DEPTRAC_BASELINE' => '',
            'QN_CONFIG' => '',
            'QN_BASE_BRANCH' => '',
            'QN_STRATEGY' => '',
            'QN_FAIL_UNDER' => '',
            'QN_MAX_DROP' => '',
            'QN_MAX_COGNITIVE_COMPLEXITY' => '',
            'QN_MAX_COMPLEXITY_INCREASE' => '',
            'QN_MAX_CYCLOMATIC_COMPLEXITY' => '',
            'QN_MAX_CYCLOMATIC_INCREASE' => '',
            'QN_MIN_TYPE_COVERAGE' => '',
            'QN_MAX_TYPE_COVERAGE_DROP' => '',
            'QN_MAX_DEBT' => '',
            'QN_MAX_DEBT_INCREASE' => '',
            'QN_MAX_CRAP' => '',
            'QN_MAX_CRAP_INCREASE' => '',
            'QN_NEW_FILE_COVERAGE_THRESHOLD' => '',
            'QN_REF' => '',
            'QN_REMOTE' => '',
            'QN_PUSH' => 'false',
            'QN_MR_COMMENT' => 'false',
            'QN_GITLAB_CODEQUALITY' => '',
            'QN_MARKDOWN_OUT' => '',
        ]));
        self::assertFileDoesNotExist($this->git->repoDir . '/gl-code-quality-report.json');
    }

    /**
     * @param array<string, string> $env
     *
     * @return list<string>
     */
    private function runPosixTemplateScript(string $script, array $env): array
    {
        $process = new Process(['/bin/sh', '-c', $script], $this->git->repoDir, $env);
        $process->mustRun();

        $output = trim($process->getOutput(), "\n");

        return $output === '' ? [] : explode("\n", $output);
    }
}
