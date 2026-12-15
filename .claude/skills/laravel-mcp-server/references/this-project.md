# Notes for this repository (Turbo POS, `larament/`)

Read with SKILL.md. Where this file and the skill differ, this file wins for this repo.

**The server is built and live at `/mcp/pos`.** Current behaviour, access gates, deployment and the evaluation set are in
`docs/dev/ai-mcp.md`; read it before changing anything. Work here is adding or fixing tools, not setting up.

- **Laravel 11, not 13.** Pin `laravel/mcp:~1.1.2` (1.2+ requires Laravel 12) and
  `laravel/passport:~13.11.0` (13.12+ requires Laravel 12). Both resolve against our lock
  (checked 2026-11-19). Unpin when the app moves to Laravel 12.
- **No `laravel/ai`.** There is nothing to bridge: write native `Laravel\Mcp\Server\Tool`
  classes that call the existing report services (`app/Services/**`, `app/Core/Orders/SalesBreakdown.php`,
  `app/Services/Reports/ReturnsAggregates.php`, `ReportTerminalScope`). Skip `BridgedTool`.
- **OAuth sign-in goes through Filament `/admin/login`**, not Fortify or the Inertia login, so checklist item 5 does not
  apply. `McpServiceProvider` owns the consent view, token lifetimes, rate limit and trusted proxies; it refuses badge
  (barcode) sessions and users who fail `McpAccess::denial()`.
- **Auth guard:** `api` uses the passport driver and is used only by the MCP route.
- **Permissions:** Spatie, all on `web` (`User::$guard_name`). `User::hasPermissionTo` also applies
  `FeatureService::isPermissionDisabled` (god-mode) and lets the vendor through.
- **Vendor user** is hidden by `HidesVendorScope`; resolve users with `withoutGlobalScopes()` only where needed.
- **Business date:** orders use `shifts.business_date` via `orders.shift_id`; never filter by `created_at`.
  `.env.example` sets `APP_TIMEZONE=Africa/Cairo`; the config fallback is UTC.
- **Gating:** `OptionalFeature::AI_ASSISTANT` + `use_ai_assistant`; direct queries need `OptionalFeature::AI_QUERIES` and are for the vendor and admins only.
- **In-app text** (consent page, settings, errors shown to users) must be Modern Standard Arabic.
- Plan doc: https://claude.ai/artifact/9V78qdttfEzrqe9q7xSRNp
- **Remote only** (Habib, 2026-11-19): no `Mcp::local` / stdio server for this app. Skip SKILL.md section 1's stdio steps; test tools with Pest and connect clients (incl. Claude Code via `claude mcp add --transport http`) to `/mcp/pos`.
- **Layout (as built):** tools extend `App\Mcp\Tools\BusinessTool` (report-page gate, one JSON envelope,
  call log). Register new tools in `BusinessServer::TOOLS`. Playbook prompts are Markdown files in
  `resources/ai/playbooks/*.md`; their `requires:` front matter names the tools they need, and the prompt is
  listed only when the user may call all of them. No `SkillPrompt` class. Resources: `pos://glossary`
  (`resources/ai/glossary.md`) and `pos://business-profile`. Answer eval set: `docs/dev/ai-mcp.md#evaluation`.
