# Brief: sales point tabs in every report + users assigned to one sales point

Requested by Habib (2026-12-02):

> * we want the same tab terminal filter that in the current-shift-report in all other reports
> * we want to assign users to a certain terminal where it can only see reports and shift session of that
>   terminal and الكل and other terminal showed disabled, ex: if i assign the terminal to user A, then when
>   user A open any report it automatic filter by this terminal

App: `larament/` (Laravel 11, Filament 5, Pest 4, Inertia/React POS). UI text in Modern Standard Arabic (فصحى),
never Egyptian dialect. A terminal is «منفذ بيع» / «منافذ البيع» (never «درج»).

**Everything here only exists while multiple terminals are on** (`FeatureService::multiTerminalEnabled()`).
When it is off: no tabs, no user field, and a user's saved `terminal_id` is ignored everywhere (behaviour
exactly as today). Users with no assigned terminal see everything as today (tabs free to pick).

## What exists already (reuse it, do not duplicate)

- `app/Services/Reports/ReportTerminalScope.php` — per-request scope: `setFromFilters()`, `set()`, `id()`,
  `active()`, `orders($query, $column)`, `money($query, $column)` (via terminal sessions), `sessionIds()`,
  `openingCash()`, static `tabs($shiftIds)`.
- `app/Filament/Components/ReportTerminalTabs.php` — the `ToggleButtons` tabs on the current-shift
  («تقرير اليوم») and shift-period reports.
- `app/Filament/Widgets/Concerns/ScopesReportToTerminal.php` — widget trait calling `setFromFilters`.
- Orders: `orders.terminal_id`. Money rows (payments, expenses, revenues, order returns, external
  collections, settlements): `terminal_session_id` → `terminal_sessions.terminal_id`.
- POS desk: `OrderController::index()/deskOrders()/deskExpenses()`, `resources/js/Pages/Orders/Index.tsx`
  has a "this device only" toggle filtering `order.terminal_id`.
- Drawers: `app/Http/Controllers/TerminalController.php` (open, handover, close, closeOther),
  `app/Terminals/TerminalSessionService.php`, `TerminalSessionResolver.php`,
  `app/Filament/Widgets/Terminals/ShiftDrawersTable.php`, shift money page `app/Filament/Pages/ShiftMoney/`
  + `app/Filament/Widgets/ShiftMoney/*`.

## 1. Assign a user to a sales point

- Migration: `users.terminal_id` nullable FK → `terminals`, `nullOnDelete()`.
- `User::terminal()` belongsTo; `$fillable`/casts as the model uses.
- `UserResource` form: `Select::make('terminal_id')` label «منفذ البيع المخصص», placeholder «كل منافذ البيع»,
  helper text «عند التحديد لا يرى المستخدم في التقارير وجلسات الوردية إلا هذا المنفذ.», options = terminals
  (ordered `sort`, `id`), `visible(fn () => multiTerminalEnabled())`. Optional table column, same visibility.
- One place answers "which sales point is this user locked to": e.g. `App\Terminals\UserTerminalLock`
  (or a method on `FeatureService`/`User`, your call, keep it tiny):
  `forUser(?User $user = null): ?int` = null when multi-terminal off, no user, or no/missing terminal; else
  the terminal id. Vendor (god mode) and users without assignment → null. Do not special-case admin: if
  Habib assigns an admin, the admin is locked too.

## 2. Enforce it in `ReportTerminalScope` (server side)

- The lock wins over everything: `id()` returns the locked terminal for the signed-in user even if
  `setFromFilters()`/`set()` were never called or were given «الكل» / another terminal id. Picked tabs still
  work for unlocked users exactly as now.
- Careful: the scope is a container instance per request. Resolve the lock lazily from `auth()->user()`
  so tests that act as different users in one process still work (or reset it in `setFromFilters`).
- Internal callers that deliberately need the whole shift (if any: grep `ReportTerminalScope` uses of
  `set(`) must still be safe for locked users: a locked user never sees other terminals' numbers.
- Tabs: `ReportTerminalScope::tabs()` gains a mode without shifts (see §3) and, for a locked user, always
  includes the locked terminal's tab (even if it had no session in those shifts) and shows the tabs even
  when only one other terminal exists, so the user sees which sales point the report is for.

## 3. Tabs on every sales/money report

`ReportTerminalTabs::make(?Closure $shiftIds = null)`:
- with `$shiftIds` = as today (terminals that worked in those shifts); without = every terminal
  (ordered `sort`, `id`) — tabs shown when there are ≥ 2 terminals (or the user is locked).
- `default()` = locked terminal id (string) or `ALL`.
- Locked user: state forced to the locked terminal (`afterStateHydrated` / `formatStateUsing`),
  `disableOptionWhen(fn ($value) => $value !== (string) $lockedId)` so «الكل» and the other tabs show
  disabled. Server side is still enforced by §2 (a tampered Livewire payload changes nothing).

Add the tabs (top of the filters form) and scope the numbers in these reports
(`app/Filament/Pages/Reports/` + their widgets + their services in `app/Services/`, `app/Services/Reports/`,
`app/Modules/*`):

| Report | Orders scoped by | Money scoped by |
|---|---|---|
| CashierCommissionReport | orders.terminal_id | — |
| CashierPerformanceDetails | orders.terminal_id | payments via session |
| ChannelPerformanceReport (+ `Services/Reports/Channels`) | orders.terminal_id | — |
| CustomFeesReport | orders.terminal_id | — |
| CustomersPerformanceReport | orders.terminal_id | returns via session |
| DailyComparisonReport | orders.terminal_id | — |
| EquipmentReport | orders.terminal_id (already partly scoped) | — |
| ExpensesReport (expenses + revenues) | — | expenses/revenues via session |
| PeakHoursPerformanceReport | orders.terminal_id | — |
| ProductsSalesPerformanceReport | orders.terminal_id | returns via session |
| ReturnsReport | — | order_returns via session (already partly scoped via `ReturnsAggregates`) |
| ShiftLogsReport | shift logs of the shifts/sessions of that terminal (decide sensibly, document it) | |
| CurrentShiftReport / PeriodShiftReport | already scoped — only add the lock + disabled tabs | |

Also: any module report widgets that sit on those pages (`app/Modules/*/Filament/Widgets`), and the stats
in each report's header. Returns subtract from sales in several reports: the returns side must be scoped
the same way as the sales side or numbers go negative/wrong.

Where a report's widget does not use `InteractsWithPageFilters` yet, add it + `ScopesReportToTerminal`, or
apply the scope inside the service call — whichever matches that report's style. Pass the scope through the
service methods rather than reading `auth()` inside SQL builders when that is cleaner.

**Shifts dropdown**: in `PeriodWithShiftFilterFormComponent` (filterType = shifts) a locked user only sees
shifts in which their terminal had a drawer session.

**Out of scope** (leave as today, mention in docs): inventory/warehouse reports (StockReport,
InventoryMovementsReport, ItemLedgerReport, CostHistoryReport, InventoryDocumentReport) — stock belongs to
warehouses, not sales points; MCP/AI tools.

**Exports** from these reports: must respect the lock (a locked user's export only holds their terminal).
For unlocked users, if the export is easy to scope to the picked tab, do it; otherwise leave whole-period
as PR #63 did, and say so in docs.

## 4. Shift sessions for a locked user

- POS desk (`OrderController` index props `orders`, `expenses`, receivables if per-session, and the live
  partial reloads): only orders with `orders.terminal_id` = locked terminal and expenses of that terminal's
  sessions. In `Orders/Index.tsx` the "this device only" toggle is hidden/forced for a locked user (send a
  prop, e.g. `lockedTerminalId`).
- Opening / taking over a drawer (`TerminalController::showOpen/open/showHandover/handover`, service
  layer): a locked user may only open or take over a session on their own terminal. On another device's
  terminal: refuse with «هذا المستخدم مخصص لمنفذ البيع «:name» ولا يمكنه العمل على منفذ بيع آخر.» (enforce in
  the service/controller, not only UI). `closeOther` on another terminal's session: refused likewise.
- Shift money page + `ShiftDrawersTable` (current/period): locked user sees only their terminal's sessions,
  expenses, revenues; the drawer select in create/edit forms lists only their sessions; summary stats
  scoped (reuse `ReportTerminalScope`).
- Order view/edit outside these screens: not in scope (TerminalSeparation already governs acting on
  orders when separation is on).

## 5. Tests (Pest, `tests/Feature/...`, SQLite in-memory)

Write focused tests (look at existing terminal/report tests for fixtures, e.g. grep `ReportTerminalScope`,
`TERMINAL_SEPARATION`, `MULTI_TERMINAL` in `tests/`):
- `ReportTerminalScope`: locked user → `id()` is the lock even after `setFromFilters(['terminal' => 'all'])`
  or another id; unlocked user → picks work; multi-terminal off → lock ignored.
- At least 4 report services/widgets (e.g. products sales, daily comparison, expenses, returns, cashier
  commission) give terminal-only numbers for a locked user and full numbers for an unlocked one.
- Tabs: locked user's other options disabled, default = lock (Livewire test on one report page).
- User form shows/saves `terminal_id` only with multi-terminal on.
- POS: locked user's desk props hold only their terminal's orders; opening a drawer on another terminal is
  refused; own terminal works.
- Shift money page: locked user sees only their terminal's sessions.

Known baseline: ~80–86 pre-existing failing tests on master; judge by **no new failures**. Run new/touched
test files directly, then `./vendor/bin/pest --parallel` once and compare the failure list with master.
`./vendor/bin/pint` on changed files, `./vendor/bin/phpstan analyse` (no new errors), `npm run build` if
TSX changed.

## 6. Docs

- `docs/admin/users.md`: the new «منفذ البيع المخصص» field (فصحى).
- `docs/admin/reports.md`: sales point tabs on all sales/money reports, locked users, out-of-scope reports.
- `docs/dev/` (architecture or modules page that covers terminals): `users.terminal_id`, lock helper,
  `ReportTerminalScope` precedence.
- One line in `CHANGELOG.md`.
- `bash scripts/docs-check.sh` must pass.

Keep edits local: no reformatting of untouched code, no unrelated refactors.
