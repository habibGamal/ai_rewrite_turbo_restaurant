# Changelog

All notable changes to this project will be documented in this file.

## Unreleased

- Removed the unused Cypress E2E/component test setup (`larament/cypress/`, `larament/cypress.config.ts`, `larament/.github/workflows/cypress.yml`, and Cypress npm scripts/packages) in favor of the `e2e/` stack.

- Added `pos:import-history` Artisan command and `App\Services\HistoryImport` pipeline to validate, dry-run, import, roll back, and platform-push historical POS orders from Excel workbooks without firing model observers or altering stock. See `docs/dev/ops/history-import.md`.

- Added `e2e/`: a Docker stack (POS, website, MariaDB, Mailpit, optional Cloudflare tunnel and runner) with a `--reuse-host` low-download mode, seed scripts that link the POS and the website, Paymob test-mode wiring, and e2e tests whose agent steps run on agy over ACP. See `docs/dev/ops/e2e-stack.md`.
- Fixed the e2e stack on Windows: the PHP image builds again (extension installer, `ext-calendar`), `stack.sh` works from Git Bash, opcache makes requests take about a second instead of minutes on Docker Desktop, a stale `public/hot` no longer blanks the pages, and agy's step-tool calls are recognised (`e2e/scripts/patch-acp-agy.mjs`). New `stack.sh restart`.
- e2e Phase 1: `stack.sh ctl` test hooks (`e2e/ctl/`), a richer seed (variants, mapped and unmapped extras, a combo, coupons, a second branch; ids in `e2e/.e2e/seed.json`), an `ngrok` profile (`stack.sh up --ngrok`), and the regression suite `e2e/tests/regression.e2e.ts` (R1 to R12, plus R7b) that checks past POS ↔ website bugs without a model.
- e2e Phase 2: `e2e/tests/orders.e2e.ts`, `items.e2e.ts` and `pricing.e2e.ts` (O1–O8, I1–I10, P1–P7) check that website orders reach the POS with the right lines, notes and totals. Three current bugs are kept as expected-fail tests (double submit creates two orders, untranslated coupon messages, item notes dropped by the cart API).
- e2e Phase 3: `e2e/tests/availability.e2e.ts`, `mapping.e2e.ts` and `status-sync.e2e.ts` (A1–A12, M1–M7, S1–S10) cover POS outages and recovery, product mapping and import, and POS → website status updates. Two current bugs are kept as expected-fail tests (a wrong branch API key is retried for 24 hours instead of failing, a POS return is never sent to the website).
- e2e: O8b and Y11b are normal tests again now that turbo_tenant PR #18 fixes them.
- e2e Phase 4: `e2e/tests/payments.e2e.ts` (Y1–Y11) covers cash on delivery and Paymob test-mode payments through the ngrok tunnel: abandoned checkout, redirect before webhook, duplicate and badly signed webhooks, paid while the POS is down, refunded orders, online payment switched off. The card-entry test runs only with `E2E_PAYMOB_CARD_TESTS=1`. Two current bugs are kept as expected-fail tests (no recovery for a lost Paymob webhook, which also turns R11 from skipped into expected-fail; the place-order API accepts card payment while online payment is off).
- Fixed the channels report (and the other reports that group refunds by channel and date) failing with SQL error 1055 on MariaDB / strict MySQL: `ReturnsAggregates::groupedBy` now groups by its `group_key` alias instead of repeating the expression.
- Shared docs theme check: `scripts/docs-theme.sh` (verify / lock / pull) and `docs/.vitepress/theme.lock` keep the theme identical across the POS, website and platform docs; `docs-check.sh` fails when they differ. The style guide explains how to run the three sites together.
- Restructured `docs/` into the six-section Arabic-default layout (`start/`, `guide/`, `admin/`, `integrations/`, `dev/`, `dev/ops/`), added the shared VitePress theme with product switcher and client-side redirects, added `DOCS_PUBLIC=1` public build mode, generated user glossary from `.workspace/GLOSSARY.md`, added `docs/dev/style-guide.md` and `docs/dev/ops/runbooks.md`, and updated `scripts/docs-check.sh`.
- Unified technical and user documentation under `docs/`, removed stale Markdown plans/reports, created `.workspace/` for agent drafts/specs/glossary, updated `AGENTS.md`, and added `scripts/docs-check.sh` with CI verification.
