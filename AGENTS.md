# Repository Guidelines

## Git & Pull Request Workflow
- Never commit directly to the `main` branch.
- For any new feature, fix, or chore, create a descriptive branch off `main` (e.g., `feat/...`, `fix/...`, `chore/...`), commit changes on that branch, and open a Pull Request against `main`.

## HTML Templates
- All dynamic values rendered in PHP HTML templates under `templates/` must be escaped via `$e(...)` (`htmlspecialchars(..., ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')`).
- Only explicitly trusted pre-rendered markup (such as SVG output from `SvgLineChartRenderer`) may be output raw, with an inline comment noting why it is trusted.
