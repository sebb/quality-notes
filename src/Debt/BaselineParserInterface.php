<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Debt;

interface BaselineParserInterface
{
    public function toolSlug(): string;

    public function parseFile(string $filePath, ?string $workspaceRoot = null): ToolDebtSummary;

    public function parseContent(string $content, string $baselineRelativePath): ToolDebtSummary;
}
