<?php

declare(strict_types=1);

namespace Sebb\QualityNotes\Report\Trend;

final readonly class HtmlTrendFormatter
{
    public function __construct(
        private SvgLineChartRenderer $chartRenderer,
    ) {
    }

    public function format(TrendReport $report): string
    {
        $title = $this->escape($report->title);
        $range = $this->escape($report->revisionRange);
        $commitCount = count($report->points);

        $body = $report->hasAnyMetrics()
            ? $this->renderKpis($report->kpis) . $this->renderCharts($report) . $this->renderHistoryTable($report->points)
            : '<section class="empty-state"><p>No recorded quality metrics found for this revision range.</p></section>';

        return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta http-equiv="Content-Security-Policy" content="default-src 'none'; style-src 'unsafe-inline';">
<title>{$title}</title>
<style>
{$this->css()}
</style>
</head>
<body>
<main class="container">
<header class="page-header">
<h1>{$title}</h1>
<p class="subtitle">Range: <code>{$range}</code> · {$commitCount} commit(s) analyzed (oldest → newest)</p>
</header>
{$body}
</main>
</body>
</html>
HTML . "\n";
    }

    /**
     * @param list<TrendKpi> $kpis
     */
    private function renderKpis(array $kpis): string
    {
        if ($kpis === []) {
            return '';
        }

        $cards = array_map(function (TrendKpi $kpi): string {
            $delta = $kpi->deltaDisplay !== null
                ? sprintf('<span class="kpi-delta kpi-%s">%s</span>', $this->escape($kpi->trendClass), $this->escape($kpi->deltaDisplay))
                : '<span class="kpi-delta kpi-neutral">single point</span>';

            return sprintf(
                '<article class="kpi-card"><span class="kpi-label">%s</span><strong class="kpi-value">%s</strong>%s</article>',
                $this->escape($kpi->label),
                $this->escape($kpi->latestDisplay),
                $delta,
            );
        }, $kpis);

        return '<section class="kpi-grid">' . implode('', $cards) . '</section>';
    }

    private function renderCharts(TrendReport $report): string
    {
        $points = $report->points;
        $charts = [];

        if ($report->hasCoverage) {
            $charts[] = $this->chartRenderer->render('Test Coverage (%)', '%', $points, [
                new TrendSeries('Coverage', '#16a34a', $this->pluckFloat($points, static fn (TrendPoint $p): ?float => $p->coveragePercentage)),
            ], 0.0, 100.0);
        }

        if ($report->hasComplexity) {
            $charts[] = $this->chartRenderer->render('Cognitive Complexity', '', $points, [
                new TrendSeries('Max', '#dc2626', $this->pluckInt($points, static fn (TrendPoint $p): ?int => $p->cognitiveMax)),
                new TrendSeries('Avg', '#f97316', $this->pluckFloat($points, static fn (TrendPoint $p): ?float => $p->cognitiveAvg), dashed: true),
            ]);
            $charts[] = $this->chartRenderer->render('Cyclomatic Complexity', '', $points, [
                new TrendSeries('Max', '#7c3aed', $this->pluckInt($points, static fn (TrendPoint $p): ?int => $p->cyclomaticMax)),
                new TrendSeries('Avg', '#a855f7', $this->pluckFloat($points, static fn (TrendPoint $p): ?float => $p->cyclomaticAvg), dashed: true),
            ]);
        }

        if ($report->hasCrap) {
            $charts[] = $this->chartRenderer->render('Max CRAP', '', $points, [
                new TrendSeries('Max CRAP', '#ca8a04', $this->pluckFloat($points, static fn (TrendPoint $p): ?float => $p->maxCrap)),
            ]);
        }

        if ($report->hasTypes) {
            $charts[] = $this->chartRenderer->render('Type Coverage (%)', '%', $points, [
                new TrendSeries('Type Coverage', '#2563eb', $this->pluckFloat($points, static fn (TrendPoint $p): ?float => $p->typeCoveragePercentage)),
            ], 0.0, 100.0);
        }

        if ($report->hasMixed) {
            $charts[] = $this->chartRenderer->render('Explicit mixed Declarations', '', $points, [
                new TrendSeries('Explicit mixed', '#db2777', $this->pluckInt($points, static fn (TrendPoint $p): ?int => $p->explicitMixed)),
            ]);
        }

        if ($report->hasDebt) {
            $charts[] = $this->chartRenderer->render('Baseline Debt', '', $points, [
                new TrendSeries('Total Debt', '#0d9488', $this->pluckInt($points, static fn (TrendPoint $p): ?int => $p->debtTotal)),
            ]);
        }

        $cards = array_map(static fn (string $svg): string => '<article class="chart-card">' . $svg . '</article>', $charts);

        return '<section class="chart-grid">' . implode('', $cards) . '</section>';
    }

    /**
     * @param list<TrendPoint> $points
     */
    private function renderHistoryTable(array $points): string
    {
        $rows = array_map(fn (TrendPoint $point): string => sprintf(
            '<tr><td><code>%s</code></td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td></tr>',
            $this->escape($point->shortSha),
            $this->escape($point->committedAt),
            $this->escape($point->subject),
            $this->formatPct($point->coveragePercentage),
            $this->formatFloat($point->maxCrap),
            $this->formatComplexity($point->cognitiveMax, $point->cognitiveAvg),
            $this->formatComplexity($point->cyclomaticMax, $point->cyclomaticAvg),
            $this->formatPct($point->typeCoveragePercentage),
            $this->formatInt($point->explicitMixed),
            $this->formatInt($point->debtTotal),
        ), array_reverse($points));

        return '<section class="table-section"><h2>Commit History (newest → oldest)</h2>'
            . '<div class="table-wrap"><table><thead><tr>'
            . '<th>Commit</th><th>Date</th><th>Subject</th><th>Coverage</th><th>Max CRAP</th>'
            . '<th>Cognitive</th><th>Cyclomatic</th><th>Types</th><th>Mixed</th><th>Debt</th>'
            . '</tr></thead><tbody>'
            . implode('', $rows)
            . '</tbody></table></div></section>';
    }

    /**
     * @param list<TrendPoint>             $points
     * @param callable(TrendPoint): ?float $fn
     *
     * @return list<?float>
     */
    private function pluckFloat(array $points, callable $fn): array
    {
        return array_map($fn, $points);
    }

    /**
     * @param list<TrendPoint>           $points
     * @param callable(TrendPoint): ?int $fn
     *
     * @return list<?int>
     */
    private function pluckInt(array $points, callable $fn): array
    {
        return array_map($fn, $points);
    }

    private function formatPct(?float $value): string
    {
        return $value !== null ? sprintf('%.2f%%', $value) : '—';
    }

    private function formatFloat(?float $value): string
    {
        return $value !== null ? sprintf('%.2f', $value) : '—';
    }

    private function formatInt(?int $value): string
    {
        return $value !== null ? (string) $value : '—';
    }

    private function formatComplexity(?int $max, ?float $avg): string
    {
        return ($max !== null && $avg !== null) ? sprintf('%d (avg %.2f)', $max, $avg) : '—';
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function css(): string
    {
        return <<<'CSS'
:root {
  color-scheme: light dark;
  --bg: #f8fafc;
  --surface: #ffffff;
  --border: #e2e8f0;
  --text: #0f172a;
  --muted: #64748b;
  --grid: #e2e8f0;
  --good: #16a34a;
  --bad: #dc2626;
}
@media (prefers-color-scheme: dark) {
  :root {
    --bg: #0f172a;
    --surface: #1e293b;
    --border: #334155;
    --text: #f1f5f9;
    --muted: #94a3b8;
    --grid: #334155;
    --good: #4ade80;
    --bad: #f87171;
  }
}
* { box-sizing: border-box; }
body { margin: 0; font-family: system-ui, -apple-system, sans-serif; background: var(--bg); color: var(--text); line-height: 1.5; }
.container { max-width: 1200px; margin: 0 auto; padding: 24px 16px; }
.page-header h1 { margin: 0 0 4px; font-size: 1.75rem; }
.subtitle { margin: 0 0 24px; color: var(--muted); font-size: 0.95rem; }
.kpi-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap: 12px; margin-bottom: 24px; }
.kpi-card { background: var(--surface); border: 1px solid var(--border); border-radius: 10px; padding: 14px; display: flex; flex-direction: column; gap: 4px; }
.kpi-label { font-size: 0.8rem; color: var(--muted); text-transform: uppercase; letter-spacing: 0.04em; }
.kpi-value { font-size: 1.4rem; }
.kpi-delta { font-size: 0.85rem; font-weight: 600; }
.kpi-good { color: var(--good); }
.kpi-bad { color: var(--bad); }
.kpi-neutral { color: var(--muted); }
.chart-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(460px, 1fr)); gap: 16px; margin-bottom: 28px; }
.chart-card { background: var(--surface); border: 1px solid var(--border); border-radius: 10px; padding: 12px; }
.chart-svg { width: 100%; height: auto; display: block; }
.chart-title { fill: var(--text); font-size: 14px; font-weight: 600; }
.chart-legend { fill: var(--muted); font-size: 11px; }
.chart-axis { fill: var(--muted); font-size: 11px; }
.chart-grid { stroke: var(--grid); stroke-width: 1; }
.chart-dot { stroke: var(--surface); stroke-width: 1.5; }
.table-section h2 { margin: 0 0 12px; font-size: 1.2rem; }
.table-wrap { overflow-x: auto; background: var(--surface); border: 1px solid var(--border); border-radius: 10px; }
table { width: 100%; border-collapse: collapse; font-size: 0.9rem; }
th, td { padding: 10px 12px; text-align: left; border-bottom: 1px solid var(--border); white-space: nowrap; }
th { color: var(--muted); font-weight: 600; font-size: 0.8rem; text-transform: uppercase; }
tr:last-child td { border-bottom: none; }
.empty-state { background: var(--surface); border: 1px solid var(--border); border-radius: 10px; padding: 32px; text-align: center; color: var(--muted); }
CSS;
    }
}
