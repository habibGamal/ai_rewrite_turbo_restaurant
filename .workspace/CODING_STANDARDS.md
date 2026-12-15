# Coding Standards

Authoritative implementation and review standards for `larament/` (used by developers and the `code-review` skill). See `AGENTS.md` for CLI commands and environment setup.

## Architecture & Modular Boundaries

- **Layering:** keep business logic in `app/Services/`, persistence helpers in `app/Repositories/`, typed payloads in `app/DTOs/`, and domain states/keys in `app/Enums/`.
- **Event-driven side effects:** put domain side effects in listeners on `App\Core\Events`, not inline inside services.
- **Modules (`app/Modules/`):** each module uses a `ModuleServiceProvider` (`bootModule()` for gated wiring, `bootAlways()` for existing-data wiring); listeners must check `ModuleServiceProvider::enabledNow($module)` at handle time.
- **Module screens & routes:** register new module/feature Filament screens in `ModuleScreens::map()` / `featureMap()`, apply the `BelongsToModule` trait on resources, and guard module routes with `module:<name>` middleware.
- **Order behaviours:** register order-type handlers via `App\Orders\OrderBehaviorRegistry` (with `module:` gating when module-owned).

## Money, Shifts & Reports

- **Shift auditing:** money changes that touch shifts must write audit rows using `AuditLogger`.
- **Net sales:** reports must compute net sales (order totals minus refunds) and account for returns.

## FilamentPHP v5

- Core admin resources live in `app/Filament/Resources/` (pages, widgets, and actions in sibling directories); module resources live in `app/Modules/<Module>/Filament/Resources/`.
- `larament/` runs Filament `~5.0`. Follow `.claude/skills/filament-development/` (the official skill, plus repo conventions in `references/this-project.md`); if an example disagrees with `larament/vendor/filament/`, vendor wins.

## Localization & Retail Wording

- **Arabic UI:** write Arabic UI strings directly or via `App\Modules\Wording::text()`. Never wrap Arabic strings in `__()` (`lang/ar.json` maps Arabic keys to English).
- **Retail-safe wording:** use `Wording::text()` for terms that vary by business type (such as restaurant words «طاولة», «مطبخ», «مطعم»). Retail overrides live in `lang/profiles/retail/ar.json`, and `ShopAdminWordingTest` / `PosRestaurantWordsTest` fail CI on leaked restaurant words.

## Frontend (React / Inertia / TypeScript)

- Pages live in `resources/js/Pages/`, shared components in `resources/js/Components/`, using `@/*` path aliases, TypeScript (`strict: true`), Ant Design (`antd` v5), Tailwind v4, and Ziggy route names.
- Gate UI elements via the Inertia shared `features` prop rather than hardcoding business types.

## Testing & Quality Gate

- **Pest PHP v4 (`tests/Feature/`, `tests/Unit/`):** uses SQLite in-memory (`phpunit.xml`). Judge runs by **no new failures** (the base branch has ~80–86 known failing tests).
- **Static analysis:** PHPStan / Larastan level 5 covering `app/`.
- **Formatting:** Laravel Pint (`./vendor/bin/pint`).
- **Pre-push gate:** run `composer review` inside `larament/` (`pint` → `pest` → `phpstan`).
- **Dev server rule:** never run `php artisan serve` (including `composer dev`).
