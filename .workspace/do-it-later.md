# Do it later

Ideas Habib decided to postpone (2026-11-30), during the grilling on the website ↔ POS e2e findings. Each item says why it waits and what we know so far.

## 1. Item-level edits and partial refunds on card-paid web orders

Today's rule (ADR 0001): for a web order paid by card, the cashier can only accept or refuse the whole order.

Later, the cashier should be able to remove a line, for example an item that's out of stock. Example: the customer paid 186 EGP for Espresso 166 + Juice 20, and there's no juice today. The cashier removes the juice, the order total becomes 166, the customer sees «مبلغ مسترد 20 ج.م», and an admin task is created to refund 20 EGP in Paymob (`PaymobService::refundTransaction` already exists).

Open points:
- Who approves a refund.
- Whether the refund can be automatic.
- What the customer is told, and when.

## 2. Combo (package) price split

The problem: a combo costs 200 EGP on the website, but its items cost more at POS prices (Espresso 166 + Latte 135 = 301). Today the gap only lives in `web_pos_diff`. The e2e test I8 records this.

There are two modes today (`turbo_tenant` `POSProductResolver.php:483`):
- the combo is linked to ONE POS product, and the chosen items go into its notes;
- no combo link: the combo is "exploded" into its items at POS prices.

Options discussed:

| Option | How it works | Good | Bad |
| --- | --- | --- | --- |
| A. Discount line | Items at POS prices + one «خصم الباقة» line (301 − 101 = 200) | Totals match; kitchen and stock see real items | Reports show items at full price plus a separate discount; the combo itself is invisible in sales |
| B. Proportional split | Each item priced at its share of 200 (200/301: Espresso 110.30, Latte 89.70) | Totals match; stock right | Odd item prices in reports; the POS must accept website line prices |
| C. Combo as one POS product | Mode A made the standard: one line «باقة الإفطار 200», choices in notes | Simple; totals match | No stock deduction per choice; no item counts in reports |
| D. Real combo in the POS (recommended long-term) | Parent line «باقة الإفطار» at 200 with child lines (Espresso, Latte) at 0, linked to it | Kitchen sees each item, stock deducts each item, reports show combo sales and item counts, totals match; the same combo can be sold in the shop | New POS feature: parent/child order items, receipt and KDS display, reports, and a website change to send this shape |

Fixed per-slot prices (each combo choice carries its own price inside the combo) are a variant of B, chosen per combo instead of computed. To decide with Habib.

## 3. Pricing and availability for a branch network

Today's rule (ADR 0003): only the products-source POS updates the website's base price and active/inactive state.

Later, a network may need:
- a different price per branch (Espresso 166 in Branch A, 170 in Branch B);
- availability per branch (Latte sold out only in Branch B).

That means the website must price and filter the menu by the branch serving the customer's area (it already routes orders to a branch by area). Open points:
- where per-branch prices live;
- how a branch's POS sends them;
- what the customer sees when an item is available in one branch but not the other.
