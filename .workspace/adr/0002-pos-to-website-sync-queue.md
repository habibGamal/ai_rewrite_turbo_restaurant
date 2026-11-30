# POS → website updates go through a queue that pauses on configuration errors

Status: accepted (2026-11-30)

Every update the POS sends to the website goes into a queue instead of being sent inline: order status changes, totals, returns, price changes and product on/off. A cashier's action therefore never fails or rolls back because the website is down. Today the POS rolls back a status change when the website can't be reached, and the cashier has to press it again.

The queue follows three rules, chosen because the website address in the POS settings is sometimes mistyped:

1. A queued item stores only what changed, for example "order 1234 → completed". It never stores the URL or the token. Every send reads the current website URL and integration token from settings, so fixing a typo redirects everything that is still waiting.
2. Saving the website URL or token in POS settings runs a connection test («اختبار الاتصال») and refuses to save when it fails, saying «تعذر الوصول للموقع» or «رمز الربط غير صحيح».
3. Configuration failures (unknown host, 401, 404) do not use up retries. They pause the queue and show the banner «مزامنة الموقع متوقفة – راجع رابط الموقع ورمز الربط», and saving correct settings resumes it at once. Only network errors and 5xx answers are retried (1 min, 5 min, 15 min, then hourly for 24 h), in order per order.

## Considered options

- Plain retries with the URL captured when the item was queued: rejected. After a typo is fixed, the retries would keep hitting the old address.
