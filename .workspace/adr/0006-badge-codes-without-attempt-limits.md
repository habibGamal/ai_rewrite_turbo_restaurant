# Badge codes have no attempt limit and no second PIN

Status: accepted (2026-12-06)

Badge codes may be as short as 4 digits so staff can type them as a PIN on a **captain station**. Habib decided that badge login has no wrong-code limit, no delay, and no extra manager PIN, because the shop's staff share one device and a lockout would block everyone. Managers who need the admin panel log in with e-mail and password, and a badge session never opens the admin panel.

## Considered Options

- **Per-IP or per-device lockout (10 per minute)**: the current behaviour. Rejected because one fumbling captain locks the whole team out of the shared station.
- **Silent 1-second pause per wrong code**: makes guessing all 10,000 four-digit codes take hours without locking anyone out. Rejected by Habib.
- **Keep the second 4-digit PIN for users with admin panel access**: protects a manager's POS powers if their code is seen. Rejected because managers use e-mail login for the admin panel.

## Consequences

- With a 4-digit code length, a script can try every code in minutes and log in as any POS user, the owner included. The exposure is limited to POS actions (orders, discounts, cancellations, returns), which the activity log attributes to the impersonated user. Shops that want more safety raise `badge_code_length`.
- Do not "fix" this by adding a rate limiter without a new decision from Habib.
- The `users.badge_pin` column stays in place, unused.
