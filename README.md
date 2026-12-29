# quality-notes

Track and compare code quality evolution (code coverage, CRAP index, cognitive & cyclomatic complexity, and explicit type coverage) in CI using native **Git notes** (`refs/notes/quality`) — with no third-party SaaS (no Codecov/Coveralls/SonarCloud), no duplicate test runs, and no commit-history pollution.

## How It Works

1. On pushes to your default branch (e.g. `main`), `quality-notes record` collects metrics from PHPUnit Clover XML (`--clover=coverage.xml`) and/or native PHP AST source analysis (`--source=src`) into a sectioned JSON snapshot containing:
   - `coverage`: project-wide and per-class statement totals, coverage percentage, and CRAP index (`max_crap`, `crap_hotspots > 30`) when present in Clover XML
   - `complexity`: project-wide and per-class cyclomatic & cognitive complexity (`total`, `avg`, `max`, and cognitive `hotspots > 15`), methods, and NCLOC
   - `types`: project-wide and per-class explicit PHP type-declaration coverage across parameters, return types, properties (including promoted), and class constants
2. It attaches that snapshot directly to the commit SHA using `git notes` under `refs/notes/quality` (merging sections automatically when recording onto an already-annotated commit) and pushes the notes ref to `origin`.
3. On pull requests or subsequent commits, `quality-notes compare` fetches `refs/notes/quality`, resolves the baseline commit per requested metric section (using `git merge-base` by default, with automatic ancestor walk-back if a commit skipped CI), and reports the exact evolution.

Because Git stores notes outside `refs/heads/*` and `refs/tags/*`, normal `git clone`, `git pull`, and `git log` stay fast and clean, and branch protection rules on `main` do not block pushing notes.

### Metric Definitions

- **Cognitive & Cyclomatic Complexity**: Scored per named method and function (including anonymous-class methods and nested named functions without double-counting inside enclosing bodies). Closures and arrow functions contribute to their enclosing method's complexity (with `+1` cognitive nesting per SonarSource rules) and are not counted as separate methods. Cognitive complexity follows SonarSource rules (`match` is scored like `switch`, direct recursion only, and braced `else { if }` increases nesting whereas `elseif` / unbraced `else if` does not).
- **Explicit Type Coverage**: Measures explicit native PHP type declarations across parameters, return types (excluding `__construct`, `__destruct`, and `__clone`), properties (including promoted properties), and class constants — including closure and arrow-function parameters and return types. Files or projects with `0` declarations report `100.00%` (consistent with `0`-statement coverage). Explicit `mixed` declarations remain counted inside `typed` so `--min-type-coverage` and `--max-type-coverage-drop` stay backward-compatible and do not react to `mixed` changes; instead, `mixed` counts are tracked separately, enforced via `--max-mixed-types` / `--max-mixed-types-increase`, and surfaced as `quality-notes/mixed-type-increase` findings in GitLab Code Quality reports, SARIF 2.1.0 reports, and GitHub Actions annotations.
- **CRAP Index**: Extracted from PHPUnit Clover XML `<line type="method" crap="...">` attributes when present (`crap_hotspots` counts methods strictly above `30`).
- **Baseline Debt**: Tracks ignored static-analysis and architectural boundary error counts from baseline files — supporting PHPStan (`phpstan-baseline.neon` via `--phpstan-baseline`), Psalm (`psalm-baseline.xml` via `--psalm-baseline`, counting `<code>` nodes or legacy `occurrences` attributes), and Deptrac (`deptrac.baseline.yaml` via `--deptrac-baseline`, parsing `deptrac.skip_violations` and legacy `parameters.skip_violations`) — under an extensible `debt.tools` snapshot model. PHPStan and Psalm items are keyed by normalized repository-relative POSIX file paths (PHPStan global/pathless `ignoreErrors` rules count toward the project total as `1` per entry without inventing file keys), while Deptrac items are keyed by originating FQCN (aligning directly with Clover/AST rows and resolving locations via `--source`/`--clover` when available; Deptrac-only runs skip inline file findings gracefully). All debt regressions are enforced via `--max-debt` / `--max-debt-increase` and surfaced as `quality-notes/baseline-debt-increase` findings in GitLab Code Quality reports, SARIF 2.1.0 reports, and GitHub Actions annotations. Repeating a baseline flag (or passing an array in `phpstanBaseline` / `psalmBaseline` / `deptracBaseline`) sums all listed files into the respective tool entry (avoid overlapping fragments), and re-recording the same tool slug replaces that tool's entry while preserving other tools.

## Requirements

- **PHP 8.4+** (`ext-json`, `ext-libxml`, `ext-simplexml`, `ext-tokenizer`)
- **Git**

## Installation

### Standalone PHAR (GitHub Releases)

Download `quality-notes.phar` (and optionally verify its checksum with `quality-notes.phar.sha256`) from the [Releases](https://github.com/sebb/quality-notes/releases) page:

```bash
curl -fsSLO https://github.com/sebb/quality-notes/releases/latest/download/quality-notes.phar
curl -fsSLO https://github.com/sebb/quality-notes/releases/latest/download/quality-notes.phar.sha256
sha256sum -c quality-notes.phar.sha256
chmod +x quality-notes.phar
mv quality-notes.phar /usr/local/bin/quality-notes
```

### Composer

```bash
composer require --dev sebb/quality-notes
```

### Docker (GHCR)

Multi-architecture images (`linux/amd64`, `linux/arm64`) bundling PHP 8.4 CLI, `git`, and `quality-notes.phar` are published on GitHub Container Registry (`latest`, `vX.Y.Z`, and `vX.Y`):

```bash
docker run --rm --user "$(id -u):$(id -g)" -e HOME=/tmp \
  -v "$PWD":/workspace -w /workspace \
  ghcr.io/sebb/quality-notes:latest compare --clover=coverage.xml --source=src --base=origin/main --max-drop=0
```

Passing `--user "$(id -u):$(id -g)" -e HOME=/tmp` avoids writing root-owned objects into your host `.git/` directory. Use `--no-fetch` for read-only local `compare` runs, or pass `-e GIT_AUTHOR_NAME="..." -e GIT_AUTHOR_EMAIL="..."` when running `record` locally (CI runs set an ephemeral author automatically).

### Build PHAR from Source

With [`humbug/box`](https://github.com/box-project/box) installed:

```bash
composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader
composer build:phar
```

This outputs `build/quality-notes.phar`.

## GitHub Actions Usage

Use the composite action directly in your workflow after running PHPUnit with `--coverage-clover=coverage.xml` (or with `source` alone for AST-only metrics):

```yaml
permissions:
  contents: write # Required to push refs/notes/quality on main
  pull-requests: write # Required when pr-comment is enabled

jobs:
  tests:
    runs-on: ubuntu-latest
    steps:
      - uses: actions/checkout@v6
        with:
          fetch-depth: 0 # Required so merge-base and baseline history are available

      - uses: shivammathur/setup-php@v2
        with:
          php-version: '8.4'
          coverage: pcov

      - run: composer install --no-interaction --prefer-dist
      - run: vendor/bin/phpunit --coverage-clover=coverage.xml

      - uses: sebb/quality-notes@v0.5.0
        with:
          clover-file: coverage.xml
          source: src
          base-branch: main
          max-drop: 0
          pr-comment: true
```

In the default `auto` mode, the action:
- Runs `compare` on every push and pull request (posting a Markdown report to the GitHub Actions Job Summary, optionally posting or updating a sticky PR comment when `pr-comment: true`, emitting inline diff annotations when `annotations: true`, or writing a SARIF 2.1.0 report when `sarif` is set, and printing the console report).
- Runs `record --push` when pushing to `base-branch`.

### Action Inputs

| Input | Default | Description |
| :--- | :--- | :--- |
| `mode` | `auto` | `auto`, `compare`, or `record` |
| `clover-file` | `''` | Path to the Clover XML coverage report (optional) |
| `clover-root` | `''` | Root path prefix to strip from Clover XML file paths (defaults to config or `--workspace`) |
| `source` | `''` | PHP source files or directories to analyze (comma- or newline-separated) |
| `phpstan-baseline` | `''` | PHPStan baseline NEON file paths for baseline debt tracking (comma- or newline-separated) |
| `psalm-baseline` | `''` | Psalm baseline XML file paths for baseline debt tracking (comma- or newline-separated) |
| `deptrac-baseline` | `''` | Deptrac baseline YAML file paths for baseline debt tracking (comma- or newline-separated) |
| `config` | `''` | Path to a `quality-notes.json` configuration file (optional) |
| `base-branch` | `''` | Base branch name override (auto-detected from PR base or repository default branch) |
| `strategy` | `''` | Baseline lookup strategy: `merge-base` or `direct` (defaults to config or `merge-base`) |
| `fail-under` | `''` | Minimum required overall coverage percentage |
| `max-drop` | `''` | Maximum allowed coverage drop compared to baseline |
| `max-cognitive-complexity` | `''` | Maximum allowed cognitive complexity for any method/function |
| `max-complexity-increase` | `''` | Maximum allowed increase in max cognitive complexity vs baseline |
| `max-cyclomatic-complexity` | `''` | Maximum allowed cyclomatic complexity for any method/function |
| `max-cyclomatic-increase` | `''` | Maximum allowed increase in max cyclomatic complexity vs baseline |
| `min-type-coverage` | `''` | Minimum required overall type coverage percentage |
| `max-type-coverage-drop` | `''` | Maximum allowed type coverage drop vs baseline |
| `max-mixed-types` | `''` | Maximum allowed explicit `mixed` type declarations |
| `max-mixed-types-increase` | `''` | Maximum allowed increase in explicit `mixed` type declarations vs baseline |
| `max-debt` | `''` | Maximum allowed total baseline debt |
| `max-debt-increase` | `''` | Maximum allowed increase in total baseline debt vs baseline |
| `max-crap` | `''` | Maximum allowed CRAP index for any method |
| `max-crap-increase` | `''` | Maximum allowed increase in max CRAP index vs baseline |
| `new-file-coverage-threshold` | `''` | Minimum coverage percentage below which newly added files are highlighted as low coverage (default: `0`, flags `0%` files) |
| `ref` | `''` | Git notes ref namespace (`refs/notes/<ref>`, defaults to config or `quality`) |
| `remote` | `''` | Git remote name (defaults to config or `origin`) |
| `push` | `true` | Push recorded notes back to the remote (`true` or `false`) |
| `pr-comment` | `false` | Post or update a sticky quality report comment on pull requests (`true` or `false`; `compare`/`auto` mode only, cannot be combined with `mode: record`) |
| `annotations` | `false` | Emit GitHub Actions inline diff annotations (`::warning` / `::error`) for quality findings (`true` or `false`; `compare`/`auto` mode only, cannot be combined with `mode: record`) |
| `sarif` | `''` | Write a SARIF 2.1.0 report to this file path (`compare`/`auto` mode only, cannot be combined with `mode: record`) |
| `markdown-out` | `''` | Write the Markdown quality report to this file path (`compare`/`auto` mode only, cannot be combined with `mode: record`) |
| `github-token` | `${{ github.token }}` | GitHub token used to post or update pull request comments |

### Action Outputs

| Output | Description |
| :--- | :--- |
| `sarif` | Path to the written SARIF 2.1.0 report file, if generated |

> **Note on `annotations`:** `Critical`/`Blocker` findings emit `::error` based on finding severity (and do not fail the job unless a matching quality gate is configured), while all other findings emit `::warning`. When a baseline note exists, hotspot annotations are scoped to changed files/classes, prioritized by severity (diff regressions before hotspots), and capped at `10` per level with a `::notice` summary when truncated. On non-GitHub providers (such as GitLab CI), `--github-annotations` / `annotations: true` is skipped with a warning.

> **Note on `sarif` (GitHub Code Scanning):** Unlike `annotations` (diff-scoped and capped at `10` per level), `--sarif` exports all findings produced by the collector (including pre-existing hotspots in unchanged files, matching `--gitlab-codequality`) so GitHub Code Scanning can track baselines via `partialFingerprints` — note that first uploads on large legacy repositories may surface pre-existing alerts, and GitHub rejects SARIF uploads exceeding 25,000 results or 10 MB gzip. The action writes the SARIF file without invoking `github/codeql-action/upload-sarif` itself. To upload alerts to GitHub Code Scanning (free for public repositories; requires GitHub Advanced Security / Code Security for private repositories), grant `security-events: write` and add a follow-up step:
>
> ```yaml
>       - name: Track and compare quality
>         id: quality
>         uses: sebb/quality-notes@main
>         with:
>           clover-file: coverage.xml
>           source: src
>           sarif: quality-notes.sarif
>
>       - name: Upload SARIF to GitHub Code Scanning
>         if: always() && steps.quality.outputs.sarif != ''
>         uses: github/codeql-action/upload-sarif@v3
>         with:
>           sarif_file: ${{ steps.quality.outputs.sarif }}
> ```

## Configuration File (`quality-notes.json`)

Place an optional `quality-notes.json` file at your Git repository root (or pass `--config=PATH` to `record`, `compare`, `ci`, `history`, or `backfill`) so local and CI runs share the same collector paths, Git settings, and quality gates. Explicit CLI flags always take precedence over values in the configuration file.

Discovery & path resolution:
- When `--config` is omitted, all commands auto-discover `quality-notes.json` at the Git repository root (falling back to `--workspace` / current working directory outside a Git repo).
- When a relative `--config=PATH` is passed, the current working directory is checked first, then the repository root.
- Relative `clover`, `source`, `phpstanBaseline`, `psalmBaseline`, `deptracBaseline`, `gitlabCodequality`, `sarif`, and `markdownOut` paths resolve against the directory containing the configuration file (`backfill` keeps `clover` worktree-relative, and `cloverRoot` is a raw path prefix stripped from Clover `<file name="...">` paths). `phpstanBaseline`, `psalmBaseline`, and `deptracBaseline` each accept either a single path string or a non-empty array of paths.

```json
{
  "clover": "coverage.xml",
  "cloverRoot": "/app",
  "source": ["src"],
  "phpstanBaseline": "phpstan-baseline.neon",
  "psalmBaseline": "psalm-baseline.xml",
  "deptracBaseline": "deptrac.baseline.yaml",
  "baseBranch": "main",
  "strategy": "merge-base",
  "ref": "quality",
  "remote": "origin",
  "gitlabCodequality": "gl-code-quality-report.json",
  "sarif": "quality-notes.sarif",
  "markdownOut": "quality-report.md",
  "gates": {
    "failUnder": 80,
    "maxDrop": 0,
    "maxCrap": 30,
    "maxCrapIncrease": 0,
    "maxCognitiveComplexity": 15,
    "maxComplexityIncrease": 0,
    "maxCyclomaticComplexity": 20,
    "maxCyclomaticIncrease": 0,
    "minTypeCoverage": 95,
    "maxTypeCoverageDrop": 0,
    "maxMixedTypes": 0,
    "maxMixedTypesIncrease": 0,
    "maxDebt": 25,
    "maxDebtIncrease": 0,
    "newFileCoverageThreshold": 70
  }
}
```

## CLI Usage

### `record`

Collect quality metrics and attach the sectioned JSON snapshot to a commit:

```bash
bin/quality-notes record --clover=coverage.xml --source=src --push
```

Options:
- `--clover=CLOVER` — Path to the Clover XML file generated by PHPUnit
- `--source=SOURCE` — PHP source file or directory to analyze for complexity and type coverage (repeatable)
- `--phpstan-baseline=PATH` — Path to a PHPStan baseline NEON file to track baseline debt (repeatable)
- `--psalm-baseline=PATH` — Path to a Psalm baseline XML file to track baseline debt (repeatable)
- `--deptrac-baseline=PATH` — Path to a Deptrac baseline YAML file to track baseline debt (repeatable)
- `-c, --commit=COMMIT` — Target commit ref to annotate (default: `HEAD`)
- `-w, --workspace=WORKSPACE` — Root path to strip from relative file paths (default: current working directory)
- `--clover-root=PATH` — Root path prefix to strip from Clover XML file paths (defaults to `--workspace`)
- `--config=PATH` — Path to a `quality-notes.json` configuration file
- `--ref=REF` — Git notes ref namespace (default: `quality`)
- `--remote=REMOTE` — Git remote name (default: `origin`)
- `--fetch` / `--no-fetch` — Fetch remote notes before recording (default: `--fetch`)
- `-p, --push` — Merge with remote notes and push `refs/notes/<ref>`
- `--dry-run` — Output the generated JSON note without writing to Git

### `compare`

Compare current quality metrics against the baseline note:

```bash
bin/quality-notes compare --clover=coverage.xml --source=src --base=origin/main --max-drop=0
```

Options:
- `--clover=CLOVER` — Path to the current Clover XML file generated by PHPUnit
- `--source=SOURCE` — PHP source file or directory to analyze for complexity and type coverage (repeatable)
- `--phpstan-baseline=PATH` — Path to a PHPStan baseline NEON file to track baseline debt (repeatable)
- `--psalm-baseline=PATH` — Path to a Psalm baseline XML file to track baseline debt (repeatable)
- `--deptrac-baseline=PATH` — Path to a Deptrac baseline YAML file to track baseline debt (repeatable)
- `-b, --base=BASE` — Base branch or commit reference (default: `origin/main`)
- `-s, --strategy=STRATEGY` — `merge-base` (default) or `direct`
- `-w, --workspace=WORKSPACE` — Workspace root path (default: current working directory)
- `--clover-root=PATH` — Root path prefix to strip from Clover XML file paths (defaults to `--workspace`)
- `--config=PATH` — Path to a `quality-notes.json` configuration file
- `--ref=REF` — Git notes ref namespace (default: `quality`)
- `--remote=REMOTE` — Git remote name (default: `origin`)
- `--fetch` / `--no-fetch` — Fetch remote notes before comparing (default: `--fetch`)
- `-f, --format=FORMAT` — Output format: `console` (default), `markdown`, or `json`
- `--fail-under=PERCENT` — Exit with code `1` if overall coverage is below this percentage
- `--max-drop=PERCENT` — Exit with code `1` if coverage drops by more than this percentage vs baseline
- `--max-cognitive-complexity=MAX` — Exit with code `1` if max cognitive complexity exceeds this threshold
- `--max-complexity-increase=DELTA` — Exit with code `1` if max cognitive complexity increases by more than this amount vs baseline
- `--max-cyclomatic-complexity=MAX` — Exit with code `1` if max cyclomatic complexity exceeds this threshold
- `--max-cyclomatic-increase=DELTA` — Exit with code `1` if max cyclomatic complexity increases by more than this amount vs baseline
- `--min-type-coverage=PERCENT` — Exit with code `1` if overall type coverage is below this percentage
- `--max-type-coverage-drop=PERCENT` — Exit with code `1` if type coverage drops by more than this percentage vs baseline
- `--max-mixed-types=MAX` — Exit with code `1` if explicit `mixed` type declarations exceed this threshold
- `--max-mixed-types-increase=DELTA` — Exit with code `1` if explicit `mixed` type declarations increase by more than this amount vs baseline (skipped with a warning when comparing against baseline notes recorded before `mixed` tracking was introduced)
- `--max-debt=MAX` — Exit with code `1` if total baseline debt exceeds this threshold
- `--max-debt-increase=DELTA` — Exit with code `1` if total baseline debt increases by more than this amount vs baseline (skipped with a warning when no comparable baseline debt note exists)
- `--max-crap=MAX` — Exit with code `1` if max CRAP index exceeds this threshold
- `--max-crap-increase=DELTA` — Exit with code `1` if max CRAP index increases by more than this amount vs baseline
- `--new-file-coverage-threshold=PERCENT` — Highlight newly added files with coverage below this percentage (default: `0`, flags `0%` files)
- `--gitlab-codequality=PATH` — Write a GitLab Code Quality (CodeClimate JSON) report to a file
- `--sarif=PATH` — Write a SARIF 2.1.0 report to a file

Example multi-metric Markdown output:

```markdown
### 📊 Quality Summary

Compared against `a1b2c3d`

| Metric | Baseline | Current | Change |
| :--- | ---: | ---: | :--- |
| 🛡️ Test Coverage | 80.00% | 85.00% (85/100) | 🟢 **+5.00%** |
| 💩 Max CRAP | 18.00 | 12.00 | 🟢 **-6.00** |
| 🧠 Cognitive Complexity | max 14 · avg 2.40 | max 10 · avg 1.95 | 🟢 **max -4 · avg -0.45** |
| 🕸️ Cyclomatic Complexity | max 12 · avg 2.20 | max 10 · avg 2.00 | 🟢 **max -2 · avg -0.20** |
| 🧩 Type Coverage | 88.00% | 92.50% (148/160) | 🟢 **+4.50%** |

<details>
<summary><strong>Changed Classes / Files</strong> (1)</summary>

| Class / File | 🛡️ Coverage | 💩 CRAP | 🧠 Complexity (max) | 🧩 Types |
| :--- | :--- | :--- | :--- | :--- |
| `App\Service\OrderService` | 85.00% 🟢 **+5.00%** (85/100) | 12.00 🟢 **-6.00** | 🟢 cog 10 (**-4**, tot 24, **-8**) · cyc 10 (**-2**, tot 30, **-4**) | 92.50% 🟢 **+4.50%** (148/160) |

</details>
```

### `history`

Inspect recent commits or a double-/triple-dot Git commit range along with their quality evolution (each commit computes per-section deltas against the nearest preceding note containing that section along its first-parent chain, walking up to 50 first-parent commits back outside the displayed commits):

```bash
bin/quality-notes history --limit=10
bin/quality-notes history v0.1.0..v0.2.0
bin/quality-notes history main..HEAD
bin/quality-notes history main...feature
```

Arguments:
- `[<range>]` — Optional Git commit reference or double-/triple-dot range to inspect (e.g. `v0.1.0..v0.2.0`, `main..HEAD`, `main...feature`; cannot be combined with `--branch`)

Options:
- `-l, --limit=LIMIT` — Maximum number of commits to display (default: `10` for single refs, unlimited for double-/triple-dot commit ranges)
- `-b, --branch=BRANCH` — Branch or commit ref to inspect (default: `HEAD`; cannot be combined with `<range>`)
- `--config=PATH` — Path to a `quality-notes.json` configuration file
- `--ref=REF` — Git notes ref namespace (default: `quality`)
- `--remote=REMOTE` — Git remote name (default: `origin`)
- `--fetch` / `--no-fetch` — Fetch remote notes before reading history (default: `--fetch`)

You can also view quality notes directly with native Git commands:

```bash
git fetch origin refs/notes/quality:refs/notes/quality
git log --show-notes=quality -n 5
```

### `report`

Generate multi-commit trend reports and charts from recorded `refs/notes/quality` history — either as a self-contained static HTML dashboard (pure inline SVG + CSS, zero JavaScript, dark/light theme) or as Mermaid `xychart-beta` charts (rendered natively by GitHub and GitLab Markdown):

```bash
bin/quality-notes report --out=quality-trends.html
bin/quality-notes report --format=mermaid --limit=20
bin/quality-notes report v0.1.0..v0.6.0 --title="Release Quality Trends" --out=trends.html
```

Arguments:
- `[<range>]` — Optional Git commit reference or double-/triple-dot range to inspect (e.g. `v0.1.0..v0.6.0`, `main..HEAD`; cannot be combined with `--branch`)

Options:
- `-f, --format=FORMAT` — Output format: `html` (default) or `mermaid`
- `--out=PATH` — Write the generated report to a file instead of stdout
- `--title=TITLE` — Custom report title
- `-l, --limit=LIMIT` — Maximum number of commits to inspect (default: `50` for single refs, unlimited for double-/triple-dot commit ranges)
- `-b, --branch=BRANCH` — Branch or commit ref to inspect (default: `HEAD`; cannot be combined with `<range>`)
- `--first-parent` / `--no-first-parent` — Follow only the first parent on merge commits (default: `--first-parent`)
- `-w, --workspace=WORKSPACE` — Workspace root path (default: current working directory)
- `--config=PATH` — Path to a `quality-notes.json` configuration file
- `--ref=REF` — Git notes ref namespace (default: `quality`)
- `--remote=REMOTE` — Git remote name (default: `origin`)
- `--fetch` / `--no-fetch` — Fetch remote notes before reading history (default: `--fetch`)

### `backfill`

Populate missing quality notes on recent commits or a double-/triple-dot commit range by checking out each commit in a temporary `git worktree` (without touching your working directory). Pass `--source=src` without `--command` for fast AST-only historical backfilling without running PHPUnit, or pass `--phpstan-baseline=phpstan-baseline.neon` / `--psalm-baseline=psalm-baseline.xml` alone to read baseline blobs directly via `git show` with zero worktree checkout:

```bash
bin/quality-notes backfill --limit=10 --push
bin/quality-notes backfill --source=src --limit=50 --push
bin/quality-notes backfill --phpstan-baseline=phpstan-baseline.neon --limit=50 --push
bin/quality-notes backfill --psalm-baseline=psalm-baseline.xml --limit=50 --push
bin/quality-notes backfill --deptrac-baseline=deptrac.baseline.yaml --limit=50 --push
bin/quality-notes backfill v0.1.0..v0.2.0 --command='XDEBUG_MODE=coverage vendor/bin/phpunit --coverage-clover=coverage.xml' --clover=coverage.xml --source=src --push
```

Arguments:
- `[<range>]` — Optional Git commit reference or double-/triple-dot range to inspect (e.g. `v0.1.0..v0.2.0`, `main..HEAD`, `main...feature`; cannot be combined with `--branch`)

Options:
- `-l, --limit=LIMIT` — Maximum number of commits to inspect (default: `10` for single refs, unlimited for double-/triple-dot commit ranges)
- `-b, --branch=BRANCH` — Branch or commit reference to inspect (default: `HEAD`; cannot be combined with `<range>`)
- `--source=SOURCE` — PHP source file or directory to analyze without running tests (repeatable)
- `--phpstan-baseline=PATH` — Path to a PHPStan baseline NEON file to track baseline debt without running tests (repeatable; reads blobs directly via `git show` when `--source` and `--command` are omitted)
- `--psalm-baseline=PATH` — Path to a Psalm baseline XML file to track baseline debt without running tests (repeatable; reads blobs directly via `git show` when `--source` and `--command` are omitted)
- `--deptrac-baseline=PATH` — Path to a Deptrac baseline YAML file to track baseline debt without running tests (repeatable; reads blobs directly via `git show` when `--source` and `--command` are omitted)
- `-c, --command=COMMAND` — Shell command to generate the Clover XML file in the worktree (defaults to PHPUnit when `--source` is not used)
- `--clover=CLOVER` — Relative path to the Clover XML file generated inside the worktree (default: `coverage.xml`)
- `-f, --force` — Recompute and overwrite commits that already have the requested quality sections
- `--config=PATH` — Path to a `quality-notes.json` configuration file
- `--ref=REF` — Git notes ref namespace (default: `quality`)
- `--remote=REMOTE` — Git remote name (default: `origin`)
- `--fetch` / `--no-fetch` — Fetch quality notes before backfilling (default: `--fetch`)
- `-p, --push` — Push updated notes back to the remote after backfilling

### `ci`

Run CI orchestration in a single pass with automatic provider detection (`GITLAB_CI=true` or `GITHUB_ACTIONS=true`): fetches the base branch and remote notes, prints the console report, optionally writes Markdown / GitHub Job Summary / sticky PR or MR comments, enforces quality gates, and records/pushes `refs/notes/<ref>` on default-branch pushes:

```bash
bin/quality-notes ci --clover=coverage.xml --source=src --max-drop=0 --comment
```

Options:
- `--clover=CLOVER` — Path to the current Clover XML file generated by PHPUnit
- `--source=SOURCE` — PHP source file or directory to analyze for complexity and type coverage (repeatable)
- `--phpstan-baseline=PATH` — Path to a PHPStan baseline NEON file to track baseline debt (repeatable)
- `--psalm-baseline=PATH` — Path to a Psalm baseline XML file to track baseline debt (repeatable)
- `--deptrac-baseline=PATH` — Path to a Deptrac baseline YAML file to track baseline debt (repeatable)
- `--mode=MODE` — CI execution mode: `auto` (default), `compare`, or `record`
- `--provider=PROVIDER` — CI provider: `auto` (default), `gitlab`, `github`, or `generic`
- `-b, --base-branch=BRANCH` — Base branch name override (defaults to `CI_MERGE_REQUEST_TARGET_BRANCH_NAME` / `CI_DEFAULT_BRANCH` on GitLab, `GITHUB_BASE_REF` / `main` on GitHub)
- `-s, --strategy=STRATEGY` — `merge-base` (default) or `direct`
- `-w, --workspace=WORKSPACE` — Workspace root path (default: current working directory)
- `--clover-root=PATH` — Root path prefix to strip from Clover XML file paths (defaults to `--workspace`)
- `--config=PATH` — Path to a `quality-notes.json` configuration file
- `--ref=REF` — Git notes ref namespace (default: `quality`)
- `--remote=REMOTE` — Git remote name (default: `origin`)
- `--fetch` / `--no-fetch` — Fetch base branch and quality notes before comparing/recording (default: `--fetch`)
- `-p, --push` / `--no-push` — Push recorded quality notes back to the remote (default: `--push`)
- `--comment` — Post or update a sticky quality report comment on pull/merge requests (cannot be combined with `--mode=record`)
- `--markdown-out=PATH` — Write the generated Markdown report to a file (cannot be combined with `--mode=record`)
- `--gitlab-codequality=PATH` — Write a GitLab Code Quality (CodeClimate JSON) report to a file (cannot be combined with `--mode=record`)
- `--sarif=PATH` — Write a SARIF 2.1.0 report to a file (cannot be combined with `--mode=record`)
- `--github-annotations` — Emit GitHub Actions workflow command annotations (`::warning` / `::error`) for quality findings (cannot be combined with `--mode=record`; skipped with a warning on non-GitHub providers)
- Quality gates: `--fail-under`, `--max-drop`, `--max-cognitive-complexity`, `--max-complexity-increase`, `--max-cyclomatic-complexity`, `--max-cyclomatic-increase`, `--min-type-coverage`, `--max-type-coverage-drop`, `--max-mixed-types`, `--max-mixed-types-increase`, `--max-debt`, `--max-debt-increase`, `--max-crap`, `--max-crap-increase`, and `--new-file-coverage-threshold`

Provider environment variables:
- **GitLab CI:** Uses `GITLAB_CI`, `CI_DEFAULT_BRANCH`, `CI_MERGE_REQUEST_TARGET_BRANCH_NAME`, `CI_MERGE_REQUEST_IID`, `CI_COMMIT_BRANCH`, `CI_API_V4_URL`, `CI_PROJECT_ID`, `CI_PROJECT_URL` / `CI_SERVER_HOST` + `CI_PROJECT_PATH`, `CI_JOB_URL`, `CI_JOB_TOKEN` (Git fetch/push auth, including note pushes), and optional `GITLAB_TOKEN` (`api` scope for sticky MR comments only; never used for Git pushes).
- **GitHub Actions:** Uses `GITHUB_ACTIONS`, `GITHUB_BASE_REF`, `GITHUB_EVENT_NAME`, `GITHUB_REF_NAME`, `GITHUB_EVENT_PATH`, `GITHUB_PR_NUMBER`, `GITHUB_REF`, `GITHUB_REPOSITORY`, `GITHUB_API_URL`, `GITHUB_SERVER_URL`, `GITHUB_RUN_ID`, `GITHUB_STEP_SUMMARY`, and `GH_TOKEN` / `GITHUB_TOKEN`.

## GitLab CI Usage

1. Set `GIT_DEPTH: 0` so Git history is available for `git merge-base` and baseline lookup (handled automatically by the reusable template below).
2. Allow CI to push `refs/notes/quality` on your default branch via `CI_JOB_TOKEN`:
   - Enable **Settings ➔ CI/CD ➔ Job token permissions ➔ Allow Git push requests to the repository** (no extra token needed for pushing notes or rendering MR Code Quality widgets via `artifacts:reports:codequality`).
3. *(Optional)* Allow sticky Merge Request comments (`mr_comment: true` / `--comment`):
   - **Comment Token (`GITLAB_TOKEN`):** Create a Project Access Token with **`Reporter`** role and **`api`** scope, and store it as a **Masked** (unprotected) CI/CD variable so merge request pipelines can post comments. `GITLAB_TOKEN` is only used for MR comments and never overrides `CI_JOB_TOKEN` for Git pushes.

### Reusable Template / Component (Recommended)

Include [`templates/quality-notes.yml`](templates/quality-notes.yml) via `include:remote` (pinning to a release tag is recommended). Because it uses GitLab's `spec:inputs` format, the same file also works as a GitLab CI/CD Component if mirrored into a GitLab catalog.

Running `quality-notes` in its own job with the official Docker image keeps your application test container independent of PHP 8.4 (for example, your test suite can run on `php:8.2-cli`):

```yaml
stages:
  - test
  - quality

test:
  stage: test
  image: php:8.2-cli
  variables:
    XDEBUG_MODE: coverage
  before_script:
    - composer install --no-interaction --prefer-dist
  script:
    - vendor/bin/phpunit --coverage-clover=coverage.xml
  artifacts:
    when: always
    paths:
      - coverage.xml
    expire_in: 1 hour
  rules:
    - if: $CI_PIPELINE_SOURCE == "merge_request_event"
    - if: $CI_COMMIT_BRANCH == $CI_DEFAULT_BRANCH

include:
  - remote: 'https://raw.githubusercontent.com/sebb/quality-notes/v0.5.0/templates/quality-notes.yml'
    inputs:
      stage: quality
      clover_file: coverage.xml
      source: src
      max_drop: '0'
```

If you run the `quality-notes` job in the same stage as `test`, override `needs:` on the job so it downloads `coverage.xml` first:

```yaml
quality-notes:
  needs:
    - job: test
      artifacts: true
```

If your runners mirror container images in a private registry, override the `image` input (for example `image: registry.example.com/mirror/quality-notes:v0.5.0`).

#### Template Inputs

> **Note:** Numeric gate thresholds must be passed as quoted strings in GitLab `inputs:` (for example `max_drop: '0'`).

| Input | Default | Description |
| :--- | :--- | :--- |
| `job_name` | `quality-notes` | Name of the generated GitLab CI job |
| `stage` | `test` | GitLab CI stage for the job |
| `image` | `ghcr.io/sebb/quality-notes:latest` | Docker image reference (tag or `@sha256:` digest) |
| `mode` | `auto` | `auto`, `compare`, or `record` |
| `clover_file` | `''` | Path to the Clover XML coverage report (optional) |
| `clover_root` | `''` | Root path prefix to strip from Clover XML file paths (defaults to config or `--workspace`) |
| `source` | `''` | PHP source files or directories to analyze (comma- or newline-separated) |
| `phpstan_baseline` | `''` | PHPStan baseline NEON file paths for baseline debt tracking (comma- or newline-separated) |
| `psalm_baseline` | `''` | Psalm baseline XML file paths for baseline debt tracking (comma- or newline-separated) |
| `deptrac_baseline` | `''` | Deptrac baseline YAML file paths for baseline debt tracking (comma- or newline-separated) |
| `config` | `''` | Path to a `quality-notes.json` configuration file (optional) |
| `base_branch` | `''` | Base branch name override (defaults to MR target branch or `$CI_DEFAULT_BRANCH`) |
| `strategy` | `''` | Baseline lookup strategy: `merge-base` or `direct` (defaults to config or `merge-base`) |
| `fail_under` | `''` | Minimum required overall coverage percentage |
| `max_drop` | `''` | Maximum allowed coverage drop compared to baseline |
| `max_cognitive_complexity` | `''` | Maximum allowed cognitive complexity for any method/function |
| `max_complexity_increase` | `''` | Maximum allowed increase in max cognitive complexity vs baseline |
| `max_cyclomatic_complexity` | `''` | Maximum allowed cyclomatic complexity for any method/function |
| `max_cyclomatic_increase` | `''` | Maximum allowed increase in max cyclomatic complexity vs baseline |
| `min_type_coverage` | `''` | Minimum required overall type coverage percentage |
| `max_type_coverage_drop` | `''` | Maximum allowed type coverage drop vs baseline |
| `max_mixed_types` | `''` | Maximum allowed explicit `mixed` type declarations |
| `max_mixed_types_increase` | `''` | Maximum allowed increase in explicit `mixed` type declarations vs baseline |
| `max_debt` | `''` | Maximum allowed total baseline debt |
| `max_debt_increase` | `''` | Maximum allowed increase in total baseline debt vs baseline |
| `max_crap` | `''` | Maximum allowed CRAP index for any method |
| `max_crap_increase` | `''` | Maximum allowed increase in max CRAP index vs baseline |
| `new_file_coverage_threshold` | `''` | Minimum coverage percentage below which newly added files are highlighted as low coverage |
| `ref` | `''` | Git notes ref namespace (`refs/notes/<ref>`, defaults to config or `quality`) |
| `remote` | `''` | Git remote name (defaults to config or `origin`) |
| `push` | `true` | Push recorded notes back to the remote (`true` or `false`) |
| `mr_comment` | `false` | Post or update a sticky quality report comment on Merge Requests (`true` or `false`; `compare`/`auto` mode only, cannot be combined with `mode: record`) |
| `gitlab_codequality` | `gl-code-quality-report.json` | Output path for the GitLab Code Quality JSON report (set to `''` to disable; skipped on CLI when `mode` is `record`, writing an empty `[]` placeholder for the artifact) |
| `markdown_out` | `''` | Optional output path for the Markdown quality report (skipped on CLI when `mode` is `record`) |
| `rules` | MR events + `$CI_DEFAULT_BRANCH` | Job `rules:` array controlling when the job runs |

### Standalone Docker Image Job

If you prefer an inline job without `include:remote`:

```yaml
quality-notes:
  stage: quality
  image:
    name: ghcr.io/sebb/quality-notes:latest
    entrypoint: ['']
  variables:
    GIT_DEPTH: '0'
  needs:
    - job: test
      artifacts: true
  script:
    - quality-notes ci --clover=coverage.xml --source=src --max-drop=0 --gitlab-codequality=gl-code-quality-report.json
  artifacts:
    when: always
    reports:
      codequality: gl-code-quality-report.json
  rules:
    - if: $CI_PIPELINE_SOURCE == "merge_request_event"
    - if: $CI_COMMIT_BRANCH == $CI_DEFAULT_BRANCH
```

### Inline PHAR in Your Test Job

If your test container already runs PHP 8.4+ and `git`, you can run the PHAR directly in the same job without artifacts:

```yaml
test:
  stage: test
  image: php:8.4-cli # Ensure git, composer, and pcov or xdebug are installed
  variables:
    GIT_DEPTH: 0
    XDEBUG_MODE: coverage
  before_script:
    - composer install --no-interaction --prefer-dist
    - curl -fsSL -o /usr/local/bin/quality-notes https://github.com/sebb/quality-notes/releases/latest/download/quality-notes.phar
    - chmod +x /usr/local/bin/quality-notes
  script:
    - vendor/bin/phpunit --coverage-clover=coverage.xml
    - quality-notes ci --clover=coverage.xml --source=src --max-drop=0 --gitlab-codequality=gl-code-quality-report.json
  artifacts:
    when: always
    reports:
      codequality: gl-code-quality-report.json
  rules:
    - if: $CI_PIPELINE_SOURCE == "merge_request_event"
    - if: $CI_COMMIT_BRANCH == $CI_DEFAULT_BRANCH
```

> **Note:** GitLab Code Quality requires repository-relative `location.path` values. If PHPUnit/Clover ran in a different directory than the CI checkout (for example `/app` vs `/builds/...`), pass `--clover-root=/app` (or set `clover_root: /app` in the template inputs / `"cloverRoot": "/app"` in `quality-notes.json`) so Clover file prefixes strip cleanly while `--workspace` stays on the Git checkout; findings whose paths remain non-repository-relative are skipped with a warning on stderr.

## License

MIT — see [LICENSE](LICENSE).
