<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Tests\Command;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Sebb\QualityNotes\Command\HistoryTarget;
use Sebb\QualityNotes\Command\Input\BaselineInput;
use Sebb\QualityNotes\Command\Input\GitNotesInput;
use Sebb\QualityNotes\Command\Input\HistoryTargetInput;
use Sebb\QualityNotes\Command\Input\MetricSourceInput;
use Sebb\QualityNotes\Command\Input\QualityGatesInput;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\MapInput;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\InvalidOptionException;
use Symfony\Component\Console\Tester\CommandTester;

final class CommandInputTest extends TestCase
{
    public function testHistoryTargetInputMapsDefaultAndExplicitValuesToHistoryTarget(): void
    {
        $defaultTarget = (new HistoryTargetInput())->toHistoryTarget();
        self::assertSame('HEAD', $defaultTarget->revisionRange);
        self::assertSame(HistoryTarget::DEFAULT_LIMIT, $defaultTarget->limit);

        $branchTarget = (new HistoryTargetInput(limit: 0, branch: 'main'))->toHistoryTarget();
        self::assertSame('main', $branchTarget->revisionRange);
        self::assertSame(1, $branchTarget->limit);

        $rangeTarget = (new HistoryTargetInput(range: 'v1.0.0..v2.0.0'))->toHistoryTarget();
        self::assertSame('v1.0.0..v2.0.0', $rangeTarget->revisionRange);
        self::assertNull($rangeTarget->limit);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Cannot specify both a commit range argument and the --branch option.');
        (new HistoryTargetInput(range: 'main..HEAD', branch: 'main'))->toHistoryTarget();
    }

    public function testQualityGatesInputConvertsAllThresholdsToQualityGates(): void
    {
        $defaultGates = (new QualityGatesInput())->toQualityGates();
        self::assertNull($defaultGates->failUnder);
        self::assertNull($defaultGates->maxDrop);
        self::assertNull($defaultGates->maxCognitiveComplexity);
        self::assertNull($defaultGates->maxComplexityIncrease);
        self::assertNull($defaultGates->minTypeCoverage);
        self::assertNull($defaultGates->maxTypeCoverageDrop);
        self::assertNull($defaultGates->maxMixedTypes);
        self::assertNull($defaultGates->maxMixedTypesIncrease);
        self::assertNull($defaultGates->maxDebt);
        self::assertNull($defaultGates->maxDebtIncrease);
        self::assertNull($defaultGates->maxCrap);
        self::assertNull($defaultGates->maxCrapIncrease);
        self::assertNull($defaultGates->maxCyclomaticComplexity);
        self::assertNull($defaultGates->maxCyclomaticIncrease);
        self::assertNull($defaultGates->newFileCoverageThreshold);

        $configuredGates = (new QualityGatesInput(
            failUnder: 80.5,
            maxDrop: 1.5,
            maxCognitiveComplexity: 15,
            maxComplexityIncrease: 2,
            maxCyclomaticComplexity: 20,
            maxCyclomaticIncrease: 1,
            minTypeCoverage: 95.0,
            maxTypeCoverageDrop: 0.5,
            maxMixedTypes: 12,
            maxMixedTypesIncrease: 0,
            maxDebt: 10,
            maxDebtIncrease: 1,
            maxCrap: 25.0,
            maxCrapIncrease: 3.5,
            newFileCoverageThreshold: 70.0,
        ))->toQualityGates();

        self::assertSame(80.5, $configuredGates->failUnder);
        self::assertSame(1.5, $configuredGates->maxDrop);
        self::assertSame(15, $configuredGates->maxCognitiveComplexity);
        self::assertSame(2, $configuredGates->maxComplexityIncrease);
        self::assertSame(20, $configuredGates->maxCyclomaticComplexity);
        self::assertSame(1, $configuredGates->maxCyclomaticIncrease);
        self::assertSame(95.0, $configuredGates->minTypeCoverage);
        self::assertSame(0.5, $configuredGates->maxTypeCoverageDrop);
        self::assertSame(12, $configuredGates->maxMixedTypes);
        self::assertSame(0, $configuredGates->maxMixedTypesIncrease);
        self::assertSame(10, $configuredGates->maxDebt);
        self::assertSame(1, $configuredGates->maxDebtIncrease);
        self::assertSame(25.0, $configuredGates->maxCrap);
        self::assertSame(3.5, $configuredGates->maxCrapIncrease);
        self::assertSame(70.0, $configuredGates->newFileCoverageThreshold);
    }

    public function testBaselineGitNotesAndMetricSourceInputsExposeDefaultsAndValues(): void
    {
        $baselines = new BaselineInput(
            phpstanBaseline: ['phpstan-baseline.neon'],
            psalmBaseline: ['psalm-baseline.xml'],
            deptracBaseline: ['deptrac-baseline.yaml'],
        );
        self::assertSame([
            'phpstan' => ['phpstan-baseline.neon'],
            'psalm' => ['psalm-baseline.xml'],
            'deptrac' => ['deptrac-baseline.yaml'],
        ], $baselines->toBaselinesByTool());

        $gitNotes = new GitNotesInput(config: 'qn.json', ref: 'custom', remote: 'upstream', fetch: false);
        self::assertSame('qn.json', $gitNotes->config);
        self::assertSame('custom', $gitNotes->ref);
        self::assertSame('upstream', $gitNotes->remote);
        self::assertFalse($gitNotes->fetch);

        $sources = new MetricSourceInput(clover: 'cov.xml', source: ['src'], workspace: '/app', cloverRoot: '/var/www');
        self::assertSame('cov.xml', $sources->clover);
        self::assertSame(['src'], $sources->source);
        self::assertSame('/app', $sources->workspace);
        self::assertSame('/var/www', $sources->cloverRoot);
    }

    public function testQualityGatesCliStringOptionsBindZeroAndRejectNonNumericInput(): void
    {
        $command = new #[AsCommand(name: 'test:gates')] class {
            public ?QualityGatesInput $captured = null;

            public function __invoke(#[MapInput] QualityGatesInput $gates): int
            {
                $this->captured = $gates;

                return Command::SUCCESS;
            }
        };

        $application = new Application();
        $application->addCommand($command);
        $tester = new CommandTester($application->find('test:gates'));

        $exitCode = $tester->execute([
            '--max-crap-increase' => '0',
            '--max-cyclomatic-complexity' => '0',
            '--max-cyclomatic-increase' => '0',
        ]);
        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertNotNull($command->captured);
        self::assertSame(0.0, $command->captured->maxCrapIncrease);
        self::assertSame(0, $command->captured->maxCyclomaticComplexity);
        self::assertSame(0, $command->captured->maxCyclomaticIncrease);

        $this->expectException(InvalidOptionException::class);
        $tester->execute(['--max-cyclomatic-complexity' => 'abc']);
    }
}
