<?php

declare(strict_types=1);

use PhpParser\NodeFinder;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use Sebb\QualityNotes\Serializer\QualitySerializer;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

return static function (ContainerConfigurator $container): void {
    $services = $container->services()
        ->defaults()
        ->autowire()
        ->autoconfigure();

    $services->load('Sebb\\QualityNotes\\', '../src/')
        ->exclude([
            '../src/ApplicationFactory.php',
            '../src/Analysis/AnalysisResult.php',
            '../src/Analysis/ComplexityAccumulator.php',
            '../src/Ci/CiContext.php',
            '../src/Ci/CiMode.php',
            '../src/Ci/CiProvider.php',
            '../src/Ci/CommentAction.php',
            '../src/Ci/HttpResponse.php',
            '../src/Command/CommandRuntime.php',
            '../src/Command/HistoryTarget.php',
            '../src/Command/HistoryTimeline.php',
            '../src/Command/HistoryTimelineEntry.php',
            '../src/Command/Input/',
            '../src/Complexity/',
            '../src/Config/ProjectConfig.php',
            '../src/Coverage/CoverageSummary.php',
            '../src/Coverage/ItemMetrics.php',
            '../src/Debt/DebtSummary.php',
            '../src/Debt/ToolDebtSummary.php',
            '../src/DependencyInjection/',
            '../src/Diff/*Diff.php',
            '../src/Diff/ItemChangeType.php',
            '../src/Diff/QualityGates.php',
            '../src/Git/BaselineResolutionStrategy.php',
            '../src/Git/GitAuthor.php',
            '../src/Git/GitNotesStorage.php',
            '../src/Git/GitRemoteAuth.php',
            '../src/Git/HistoryEntry.php',
            '../src/Git/ResolvedBaseline.php',
            '../src/Report/CodeQualityFinding.php',
            '../src/Report/CodeQualityFindingCollection.php',
            '../src/Report/CodeQualityFindingScope.php',
            '../src/Report/CodeQualityReport.php',
            '../src/Report/CodeQualitySeverity.php',
            '../src/Report/GitHubAnnotationsReport.php',
            '../src/Report/ReportFormat.php',
            '../src/Report/ReportIcon.php',
            '../src/Report/UnifiedItemRow.php',
            '../src/Snapshot/ItemLocation.php',
            '../src/Snapshot/MethodHotspot.php',
            '../src/Snapshot/MetricSection.php',
            '../src/Snapshot/QualitySnapshot.php',
            '../src/Snapshot/SourceMetadata.php',
            '../src/Support/',
            '../src/Types/',
        ]);

    $services->set(SerializerInterface::class)
        ->factory([QualitySerializer::class, 'createDefaultSerializer']);

    $services->set(HttpClientInterface::class)
        ->factory([HttpClient::class, 'create'])
        ->args([['max_redirects' => 0, 'timeout' => 15.0]]);

    $services->set(ParserFactory::class);

    $services->set(Parser::class)
        ->factory([service(ParserFactory::class), 'createForNewestSupportedVersion']);

    $services->set(NodeFinder::class);
};
