# Captain Mode («وضع الكابتن»)

Status: design agreed in grilling with Habib (2026-12-06), awaiting final OK. Implementation model: Sonnet 5.5 (Habib's explicit ask for this feature).
Terms: see **captain mode**, **captain station**, **captain**, **badge** in `.workspace/GLOSSARY.md`. Security trade-off: `.workspace/adr/0006-badge-codes-without-attempt-limits.md`.

## Goal

A shared device (e.g. a tablet in the hall) rests on the cashier screen `/orders` with nobody logged in. Any action asks for the staff member's badge (typed as a PIN or scanned), logs them in with their own permissions, and logs them out again when they return to the cashier screen.

## Off switch

- New vendor god-mode flag `OptionalFeature::CAPTAIN_MODE` (VendorConsole). Off = no behaviour change anywhere: no new screens, routes answer as today, no new buttons.

## Decisions

1. **Per device.** God mode only makes the feature available. A user with the new permission «إدارة أجهزة الكابتن» (admin role by default), logged in with e-mail and password, presses «جعل هذا الجهاز جهاز كابتن» on the device. Store it like the terminal device binding (cookie token, see `TerminalDeviceService`). An admin-panel list shows captain stations and can remove one remotely. All other devices behave exactly as today.
2. **Logged-out screen.** On a captain station with nobody logged in, `/orders` renders only the order-type tabs (open orders, tables floor, takeaway, instant sale...) read-only. Hidden: completed, cancelled, receivables and expenses tabs, «انهاء الشيفت», «إغلاق منفذ البيع», «تبديل الكاشير». Live updates must still work (the `shift.{id}` private channel needs an authorization path for a captain station without a user).
3. **Every action asks.** Opening an order, «طلب جديد», tapping a free table, scanning into the instant-sale tab, printing from a card: each opens the badge modal; after a successful login the original action continues automatically. Unknown code → «هذا البادج غير مفعل.»; user without `pos.access` is refused the same way.
4. **Logout.** On a captain station, any arrival back at `/orders` ends the captain's session (the «رجوع» button, the redirect after completing an order, the browser back button). «حفظ» and «إلغاء» stay on the order screen (`back()`), so they do not log out. Also an idle logout on the order screen after 2 minutes without a touch (shop setting, default 2).
5. **No open shift.** Show «لا توجد وردية مفتوحة» with a login button so a cashier logs in and starts the shift the normal way. Captain mode never starts a shift.
6. **Badge = PIN.** One code per user, typed or scanned, generated only (never chosen by the admin). The `badge_code_length` range becomes 4–32 for every install (`SettingKey::BADGE_CODE_MIN_LENGTH = 4`); the default stays 16.
7. **No second PIN.** Remove the managers' extra 4-digit PIN everywhere (badge login, «تبديل الكاشير», captain modal). `users.badge_pin` stays, unused.
8. **No attempt limit.** Remove the 10-per-minute badge limit and the PIN lockout everywhere; no pause. See ADR 0006.
9. **Sales points (MULTI_TERMINAL on).** A captain station is bound to a sales point like any device, so its orders carry that terminal. Captain logins skip the «استلام المنفذ» handover: the drawer stays with its cashier.
10. **Payment.** A captain may complete/pay an order if their own permissions allow it; no new rule. With sales points on, money is recorded in the station's drawer session with the captain as the user.
11. **Ownership.** The order keeps the captain who created it as its user; later edits by other captains are logged in the order's activity log under their names.

## Docs

User guide page for «وضع الكابتن» and the badge length change, `docs/dev` note on the captain-station middleware and channel auth, `CHANGELOG.md` line.

## Implementation details settled after the interview (Opus, 2026-12-06, told to Habib)

- **Two kinds of login on a captain station.**
  - *Captain login*: made through the badge modal triggered by an action. Session flag `captain_login`. It ends on (a) any full (non-partial) visit to `GET /orders`, (b) right after a one-shot action that stays on the cashier screen finishes (print from a card, an instant sale completed), (c) 2 minutes idle (setting `captain_idle_minutes`, default 2) on any POS screen, (d) the «خروج» button shown in the header while a captain is logged in.
  - *Full login*: the «دخول» button on the locked screen (also the way to start a shift or reach the money/history tabs and «انهاء الشيفت»). It shows the normal full cashier screen and ends only by «خروج» or the idle timeout.
  - Both are badge sessions (`BadgeService::SESSION_KEY`), so neither opens the admin panel. An e-mail/password login on a captain station behaves as a full login.
- **Live updates for the locked screen**: no user means no private channel; the locked screen polls `orders`/`tabs` with partial reloads every 10 seconds. Partial reloads never log anyone out.
- **Device marking**: table `captain_devices` (hashed cookie token, name, created_by, last_seen_at); service mirrors `TerminalDeviceService`. The cookie is ignored while the flag is off.
