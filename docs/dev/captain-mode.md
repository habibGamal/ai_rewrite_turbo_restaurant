# Captain mode («وضع الكابتن»)

Vendor flag `OptionalFeature::CAPTAIN_MODE` (`feature_captain_mode_enabled`, off by default). User guide: [وضع الكابتن](/guide/captain-mode). Terms: captain mode, captain station, captain in `.workspace/GLOSSARY.md`; trade-off for unlimited badge attempts: ADR 0006.

**Off means no change anywhere.** `CaptainStationService::deviceFor()` returns null while the flag is off, so the cookie is ignored; the shared prop `captainMode` is `null`; the `captain.*` routes answer 404 (the mark routes 403, because `captain.manage_devices` is a feature permission and is denied while the flag is off); the admin list answers 404 (`ModuleScreens::featureMap()`).

## Pieces

| Piece | Where |
|---|---|
| Station marking | `captain_devices` table (`name`, `token_hash` unique, `created_by`, `last_seen_at`), `CaptainDevice`, `App\Captain\CaptainStationService`. Cookie `pos_captain_station`, httpOnly, five years, only the SHA-256 hash is stored (same idea as `TerminalDeviceService`). |
| Mark / unmark | `POST` / `DELETE /captain/device` (`captain.device.mark` / `.unmark`), `auth` + `permission:captain.manage_devices`, refused for badge sessions (403). The cashier screen shows the button when `captainMode.canMarkDevice`. |
| Admin list | `CaptainDeviceResource` («أجهزة الكابتن»), list + delete only, `CaptainDevicePolicy` (permission `captain.manage_devices`). |
| Permission | `captain.manage_devices` («إدارة أجهزة الكابتن»): seeder catalog, migration `add_captain_mode_permission_and_devices` grants it to `admin` on existing installs, gated by the feature in `OptionalFeature::permissions()`. |
| Setting | `captain_idle_minutes` (default 2, 1–60), «بادج الدخول» section of the general settings, shown while the flag is on. |
| Login / logout | `POST /captain/login` (`captain.login`, JSON, guests on a station only) and `POST /captain/logout` (`captain.logout`, redirects to `/orders`). Both are outside the `auth` group. |

## The cashier screen route

`GET /orders` is registered outside the `auth` group with `captain.desk` (`CaptainStationDesk`) instead of `auth`:

- Not a station (or flag off): it delegates to the standard `Authenticate` middleware, so guests are redirected to the login page exactly as before.
- Station, nobody logged in: `OrderController::index()` renders the **locked** screen (`lockedIndex()`): type tabs only, open orders of those tabs, no customer or driver details, no `instant` payload, `captainLock.state` = `ready` | `no_shift` | `no_terminal` | `terminal_closed`. It never starts a shift and never reads a user.
- Station, captain login (session flag `captain_login`), full non-partial request: `CaptainStationService::endSession()` (logout + invalidate + new CSRF token) and the locked screen renders. A request is partial when it carries `X-Inertia-Partial-Data` or `X-Inertia-Partial-Except`; **partial reloads never log anyone out**.
- Anything else goes on to `shift`, `permission:pos.access`, `order.tab`.

Why not a web-group middleware: Laravel sorts `Authenticate` ahead of unlisted middleware, so only a route-level replacement of `auth` runs before it.

Other order routes are untouched: a guest POST to any of them is still refused by `auth`.

## Session kinds

Both are badge sessions (`BadgeService::SESSION_KEY`, so neither opens the admin panel).

| Kind | Made by | Flag | Ends on |
|---|---|---|---|
| Captain | badge modal of an action (`kind=captain`) | `captain_login` | full visit to `GET /orders`, a one-shot action (instant sale completed), cancelling the follow-up modal of an action (table form, guests count), idle timeout, «خروج» |
| Full | «دخول» (`kind=full`), or an e-mail login on a station | none | idle timeout, «خروج» |

`CaptainStationService::sessionKind()` answers `captain`, `full` or null and is shared as `captainMode.sessionKind`. The `auth` and `captainMode` shared props are Inertia closures (resolved when the response is built), because `CaptainStationDesk` may end the session after the props would otherwise have been computed. `BadgeService::authenticate()` and `login()` are shared with `BadgeLoginController` (no PIN, no rate limit).

While a captain login is on the cashier screen (a follow-up modal), `tabsPayload()` sends the type tabs only and the header hides the shift and drawer buttons.

On a station, a logged-out request to any other auth route is redirected to `/orders` (the locked screen) instead of `/admin/login` (`redirectGuestsTo` in `bootstrap/app.php`).

Logout never touches the station cookie. Idle logout is client-side only (`useIdleTimeout` in `CashierLayout`); the server has no idle clock, because a long form without requests would lose work.

## Multiple sales points

`ShiftMiddleware` skips the handover redirect when `CaptainStationService::skipsHandover()` (station and badge session). Money goes to the drawer session resolved from the device cookie (`TerminalSessionResolver`), never from the logged-in user, so a captain's payments land in the station's drawer under the captain's user id. `UserTerminalLock` and `TerminalSeparation` still apply. The locked screen needs the station to be a bound terminal device with an open drawer session.

## Frontend

- `useCaptainMode()` reads the shared prop; `endCaptainSession()` posts the logout; `useIdleTimeout()` is a coarse interval over pointer/key/touch timestamps.
- `Components/Captain/CaptainGate.tsx`: `CaptainGateProvider` wraps `Orders/Index`; `guard(action)` opens the badge modal while locked and runs the action after login. The login is an axios JSON call, because an Inertia redirect to `/orders` would end a captain session at once. After login a partial reload of `auth` and `captainMode` refreshes the page, then the action runs. `unlock()` (instant-sale tab) reloads the desk props with a partial reload.
- The locked screen polls with `router.reload({ only: ['orders', 'tabs', 'captainLock', 'currentShift'] })` every 10 seconds (no user means no private channel, so no Echo).
- `OrderCard`, `OrderTypeTab` (create, add table, table tap, instant sale) go through `guard`.
- Order ownership is unchanged: an order keeps `user_id` of its creator; edits are logged by `ShiftLoggingService` and `AuditLogger` under the acting user.

Tests: `tests/Feature/CaptainMode/CaptainModeTest.php`. The test client keeps no session cookie between requests, so pass the session flags with `withSession()`, and `withCredentials()` for JSON requests that need cookies.
