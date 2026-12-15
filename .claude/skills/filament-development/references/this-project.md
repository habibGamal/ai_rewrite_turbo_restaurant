# Notes for this repository (Turbo POS, `larament/`)

`../SKILL.md` is Filament's official skill, copied unchanged from the installed package. Don't edit it. After upgrading Filament, refresh it from the repo root:

```bash
cp larament/vendor/filament/filament/resources/boost/skills/filament-development/SKILL.md .claude/skills/filament-development/SKILL.md
```

Where this file and the skill differ, this file wins for this repo.

- **Docs:** Laravel Boost (`search-docs`, `list-artisan-commands`) is not installed. Use `larament/vendor/filament/{actions,forms,infolists,notifications,schemas,tables,widgets}/docs/`, and https://filamentphp.com/docs/5.x for panels, resources and testing.

## Building screens

- **Location:** core screens in `app/Filament/{Resources,Pages,Widgets,Actions}`; module screens in `app/Modules/<Module>/Filament/`. Both are auto-discovered.
- **Resource layout:** `Resources/<Plural>/<Model>Resource.php` with `Pages/` and `RelationManagers/`. `form()` and `table()` usually stay in the resource class; follow the neighbouring resource.
- **Module or feature screens:** register in `ModuleScreens::map()` / `featureMap()`. Resources use the `BelongsToModule` trait; report pages use `ViewerAccess`.
- **Conditional fields and columns:** `->visible(fn (): bool => app(FeatureService::class)->moduleEnabled(Module::RESTAURANT))`.
- **Text:** Modern Standard Arabic, written directly or through `Wording::text()`. Never wrap Arabic in `__()`. Reuse the navigation groups in `AdminPanelProvider`.
- **Reuse first:** `app/Filament/Actions`, `app/Filament/Components`, `app/Filament/Widgets/Concerns`.
- **No Filament tenancy:** branches and terminals are handled by the app.

## Testing

- Tests live in `tests/Feature/Filament/` or `tests/Feature/Modules/<Module>/`. `tests/Pest.php` already applies `TestCase` and `RefreshDatabase`.
- **Every test already runs as an admin** (`Tests\TestCase::setUp`), and `User::factory()->create()` assigns `admin` when no role is given, so the skill's `actingAs()` step is not needed. For access tests use `->cashier()`, `->viewer()`, `->kitchen()`, `->watcher()` or `->vendor()`, then `assertForbidden()`.
- Vendor features (deferred payment, returns…) are **off** by default: use `app(FeatureService::class)->updateFeatures([OptionalFeature::RETURNS->value => true])`. Test the off state too: the URL answers 404.
- Helper functions in test files are global: give them unique names.
