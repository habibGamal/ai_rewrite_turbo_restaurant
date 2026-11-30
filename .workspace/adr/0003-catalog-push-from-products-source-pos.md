# Only the products-source POS pushes catalog changes to the website

Status: accepted (2026-11-30)

A website product has one base price, but every branch runs its own POS. So only the POS the website imports products from (the products source, `PRODUCTS_REPO_LINK`) pushes catalog changes, through the queue in ADR 0002. The changes are a new base price and active/inactive. Branch POS changes stay local.

For example, if the main POS changes Espresso from 166 to 175 EGP, every website product (and variant) linked to that POS item gets base price 175. If Branch B switches Latte off, the website doesn't change.

Rules:

- The push updates only products already linked to a POS item. When one POS item is linked to several website products, all of them are updated. New POS products are not created automatically; they appear on the website's «استيراد منتجات نقطة البيع» page.
- The POS value overwrites a price edited by hand on the website, and the website logs the change on the product's history.
- A web order still keeps the price the customer saw. Any gap with the POS price is recorded as `web_pos_diff` («فرق سعر») and shown to staff.
- Website products with no POS link are blocked from the cart and from checkout, and listed on the admin dashboard («منتج غير مربوط بنقطة البيع»).

Pricing and availability for a whole branch network (different prices or stock per branch) is listed in `.workspace/do-it-later.md`.
