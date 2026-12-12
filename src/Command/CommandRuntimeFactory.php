<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Command;

use Sebb\QualityNotes\Command\Input\BaselineInput;
use Sebb\QualityNotes\Command\Input\GitNotesInput;
use Sebb\QualityNotes\Command\Input\MetricSourceInput;
use Sebb\QualityNotes\Config\ProjectConfigLoader;
use Sebb\QualityNotes\Git\GitNotesStorageFactoryInterface;
use Sebb\QualityNotes\Snapshot\QualitySnapshot;
use Sebb\QualityNotes\Snapshot\SnapshotAssembler;

final readonly class CommandRuntimeFactory
{
    public function __construct(
        private GitNotesStorageFactoryInterface $storageFactory,
        private ProjectConfigLoader $configLoader,
        private SnapshotAssembler $snapshotAssembler,
    ) {
    }

    public function createForWorkspace(GitNotesInput $gitNotes, ?string $workspace = null): CommandRuntime
    {
        $effectiveWorkspace = $workspace ?? (getcwd() ?: null);
        $storage = $this->storageFactory->create($effectiveWorkspace);
        $config = $this->configLoader->loadForStorage($gitNotes->config, $storage, $effectiveWorkspace);

        return new CommandRuntime(
            workspace: $effectiveWorkspace,
            storage: $storage,
            config: $config,
            ref: $config->resolveRef($gitNotes->ref),
            remote: $config->resolveRemote($gitNotes->remote),
        );
    }

    public function createForHistory(GitNotesInput $gitNotes): CommandRuntime
    {
        $storage = $this->storageFactory->create();
        $config = $this->configLoader->loadForStorage($gitNotes->config, $storage);

        return new CommandRuntime(
            workspace: null,
            storage: $storage,
            config: $config,
            ref: $config->resolveRef($gitNotes->ref),
            remote: $config->resolveRemote($gitNotes->remote),
        );
    }

    public function createForBackfill(GitNotesInput $gitNotes): CommandRuntime
    {
        $storage = $this->storageFactory->create();
        $repositoryRoot = $storage->getRepositoryRoot();
        $config = $this->configLoader->load($gitNotes->config, $repositoryRoot);

        return new CommandRuntime(
            workspace: null,
            storage: $storage,
            config: $config,
            ref: $config->resolveRef($gitNotes->ref),
            remote: $config->resolveRemote($gitNotes->remote),
            repositoryRoot: $repositoryRoot,
        );
    }

    /**
     * @param ?callable(bool, bool, bool): void $beforeCollect
     */
    public function collectSnapshot(
        CommandRuntime $runtime,
        MetricSourceInput $sources,
        BaselineInput $baselines,
        ?callable $beforeCollect = null,
    ): QualitySnapshot {
        $effectiveClover = $runtime->config->resolveClover($sources->clover);
        $effectiveCloverRoot = $runtime->config->resolveCloverRoot($sources->cloverRoot);
        $effectiveSource = $runtime->config->resolveSource($sources->source);
        $effectiveBaselines = $runtime->config->resolveBaselines($baselines->toBaselinesByTool());

        if ($beforeCollect !== null) {
            $beforeCollect($effectiveClover !== null, $effectiveSource !== [], $effectiveBaselines !== []);
        }

        return $this->snapshotAssembler->collect(
            $effectiveClover,
            $effectiveSource,
            $runtime->workspace,
            $effectiveCloverRoot,
            $effectiveBaselines,
        );
    }
}
