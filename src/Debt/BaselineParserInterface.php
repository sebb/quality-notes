<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Debt;

use Closure;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

#[AutoconfigureTag('quality_notes.baseline_parser')]
interface BaselineParserInterface
{
    public function toolSlug(): string;

    public function parseFile(string $filePath, ?string $workspaceRoot = null): ToolDebtSummary;

    /**
     * @param ?Closure(string): ?string $includeLoader
     */
    public function parseContent(string $content, string $baselineRelativePath, ?Closure $includeLoader = null): ToolDebtSummary;
}
