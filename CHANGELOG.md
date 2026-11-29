# Changelog

All notable changes to this project will be documented in this file.

## Unreleased

- Added `e2e/`: a Docker stack (POS, website, MariaDB, Mailpit, optional Cloudflare tunnel and runner) with a `--reuse-host` low-download mode, seed scripts that link the POS and the website, Paymob test-mode wiring, and e2e tests whose agent steps run on agy over ACP. See `docs/dev/ops/e2e-stack.md`.
- Fixed the e2e stack on Windows: the PHP image builds again (extension installer, `ext-calendar`), `stack.sh` works from Git Bash, opcache makes requests take about a second instead of minutes on Docker Desktop, a stale `public/hot` no longer blanks the pages, and agy's step-tool calls are recognised (`e2e/scripts/patch-acp-agy.mjs`). New `stack.sh restart`.
- e2e Phase 1: `stack.sh ctl` test hooks (`e2e/ctl/`), a richer seed (variants, mapped and unmapped extras, a combo, coupons, a second branch; ids in `e2e/.e2e/seed.json`), an `ngrok` profile (`stack.sh up --ngrok`), and the regression suite `e2e/tests/regression.e2e.ts` (R1 to R12, plus R7b) that checks past POS ↔ website bugs without a model.
- e2e Phase 2: `e2e/tests/orders.e2e.ts`, `items.e2e.ts` and `pricing.e2e.ts` (O1–O8, I1–I10, P1–P7) check that website orders reach the POS with the right lines, notes and totals. Three current bugs are kept as expected-fail tests (double submit creates two orders, untranslated coupon messages, item notes dropped by the cart API).
- e2e Phase 3: `e2e/tests/availability.e2e.ts`, `mapping.e2e.ts` and `status-sync.e2e.ts` (A1–A12, M1–M7, S1–S10) cover POS outages and recovery, product mapping and import, and POS → website status updates. Two current bugs are kept as expected-fail tests (a wrong branch API key is retried for 24 hours instead of failing, a POS return is never sent to the website).
- Fixed the channels report (and the other reports that group refunds by channel and date) failing with SQL error 1055 on MariaDB / strict MySQL: `ReturnsAggregates::groupedBy` now groups by its `group_key` alias instead of repeating the expression.
- Shared docs theme check: `scripts/docs-theme.sh` (verify / lock / pull) and `docs/.vitepress/theme.lock` keep the theme identical across the POS, website and platform docs; `docs-check.sh` fails when they differ. The style guide explains how to run the three sites together.
- Restructured `docs/` into the six-section Arabic-default layout (`start/`, `guide/`, `admin/`, `integrations/`, `dev/`, `dev/ops/`), added the shared VitePress theme with product switcher and client-side redirects, added `DOCS_PUBLIC=1` public build mode, generated user glossary from `.workspace/GLOSSARY.md`, added `docs/dev/style-guide.md` and `docs/dev/ops/runbooks.md`, and updated `scripts/docs-check.sh`.
- Unified technical and user documentation under `docs/`, removed stale Markdown plans/reports, created `.workspace/` for agent drafts/specs/glossary, updated `AGENTS.md`, and added `scripts/docs-check.sh` with CI verification.
