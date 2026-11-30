# The POS owns a web order once it accepts it

Status: accepted (2026-11-30)

After the POS accepts a web order, the POS is the source of truth and sends status and total changes to the website. The customer's order page shows the final total with «تم تعديل الطلب من الفرع». For example, a cash order of 186 EGP with a 30 EGP discount at the POS shows 156 on the website, and the customer pays 156 on delivery.

Card-paid orders are the exception. The cashier can only accept or refuse the whole order: no discounts and no line edits. Partial refunds would need a Paymob refund for every change, and that flow doesn't exist yet. Item-level edits on card orders are listed in `.workspace/do-it-later.md`.

## Consequences

- The website must accept total and line updates for an order it already sent.
- The POS hides the discount and line-edit actions for web orders paid by card.
- A full return on the POS becomes «مرتجع» on the website, and a partial return becomes «مرتجع جزئي» (see the glossary).
