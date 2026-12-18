<?php
/**
 * @var string                                                                                                                                                                                         $title
 * @var string                                                                                                                                                                                         $revisionRange
 * @var int                                                                                                                                                                                            $commitCount
 * @var bool                                                                                                                                                                                           $hasMetrics
 * @var list<\Sebb\QualityNotes\Report\Trend\TrendKpi>                                                                                                                                                 $kpis
 * @var list<string>                                                                                                                                                                                   $charts
 * @var list<array{shortSha: string, committedAt: string, subject: string, coverage: string, maxCrap: string, cognitive: string, cyclomatic: string, types: string, mixed: string, debt: string}> $historyRows
 * @var callable(string): string                                                                                                                                                                       $e
 */
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta http-equiv="Content-Security-Policy" content="default-src 'none'; style-src 'unsafe-inline';">
<title><?= $e($title) ?></title>
<style>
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
.chart-grid-line { stroke: var(--grid); stroke-width: 1; }
.chart-dot { stroke: var(--surface); stroke-width: 1.5; }
.table-section h2 { margin: 0 0 12px; font-size: 1.2rem; }
.table-wrap { overflow-x: auto; background: var(--surface); border: 1px solid var(--border); border-radius: 10px; }
table { width: 100%; border-collapse: collapse; font-size: 0.9rem; }
th, td { padding: 10px 12px; text-align: left; border-bottom: 1px solid var(--border); white-space: nowrap; }
th { color: var(--muted); font-weight: 600; font-size: 0.8rem; text-transform: uppercase; }
tr:last-child td { border-bottom: none; }
.empty-state { background: var(--surface); border: 1px solid var(--border); border-radius: 10px; padding: 32px; text-align: center; color: var(--muted); }
</style>
</head>
<body>
<main class="container">
<header class="page-header">
<h1><?= $e($title) ?></h1>
<p class="subtitle">Range: <code><?= $e($revisionRange) ?></code> · <?= $commitCount ?> commit(s) analyzed (oldest → newest)</p>
</header>
<?php if (!$hasMetrics): ?>
<section class="empty-state"><p>No recorded quality metrics found for this revision range.</p></section>
<?php else: ?>
<section class="kpi-grid"><?php foreach ($kpis as $kpi): ?><article class="kpi-card"><span class="kpi-label"><?= $e($kpi->label) ?></span><strong class="kpi-value"><?= $e($kpi->latestDisplay) ?></strong><?php if ($kpi->deltaDisplay !== null): ?><span class="kpi-delta kpi-<?= $e($kpi->trendClass) ?>"><?= $e($kpi->deltaDisplay) ?></span><?php else: ?><span class="kpi-delta kpi-neutral">single point</span><?php endif; ?></article><?php endforeach; ?></section>
<section class="chart-grid"><?php foreach ($charts as $svg): ?><article class="chart-card"><?= $svg /* Pre-rendered trusted SVG from SvgLineChartRenderer */ ?></article><?php endforeach; ?></section>
<section class="table-section"><h2>Commit History (newest → oldest)</h2><div class="table-wrap"><table><thead><tr><th>Commit</th><th>Date</th><th>Subject</th><th>Coverage</th><th>Max CRAP</th><th>Cognitive</th><th>Cyclomatic</th><th>Types</th><th>Mixed</th><th>Debt</th></tr></thead><tbody><?php foreach ($historyRows as $row): ?><tr><td><code><?= $e($row['shortSha']) ?></code></td><td><?= $e($row['committedAt']) ?></td><td><?= $e($row['subject']) ?></td><td><?= $e($row['coverage']) ?></td><td><?= $e($row['maxCrap']) ?></td><td><?= $e($row['cognitive']) ?></td><td><?= $e($row['cyclomatic']) ?></td><td><?= $e($row['types']) ?></td><td><?= $e($row['mixed']) ?></td><td><?= $e($row['debt']) ?></td></tr><?php endforeach; ?></tbody></table></div></section>
<?php endif; ?>
</main>
</body>
</html>
