# 01: Payment Methods Filament CRUD & Default Seeding

**What to build:** Admin and manager users can view, create, edit, reorder, archive/activate, and safely delete **payment methods** (`PaymentMethod`) in a dedicated Filament Resource, with default seeding and protection rules for built-in methods.

**Blocked by:** None (can start immediately)

**Status:** ready-for-agent

- [ ] A `PaymentMethod` record stores an immutable unique `code`, an Arabic display `label`, `sort_order`, active flag, system protection flag, and an optional many-to-many list of **order types** (`OrderTypeRow`).
- [ ] On creation, an admin can enter a custom `code` or have a unique slug auto-generated; once created, `code` cannot be edited while `label`, `sort_order`, active state, and **order type** restrictions remain editable.
- [ ] Empty **order type** selection means the payment method is available for all **order types**; selecting specific **order types** restricts checkout availability to only those types.
- [ ] Seeding and migration create `cash` (`كاش`, protected, permanently active) and `card` (`فيزا`, protected, permanently active) for all business types, and seed `talabat_card` (`فيزا طلبات`, unprotected) when the business type is `restaurant` or when historical transactions already reference `talabat_card`.
- [ ] `cash` and `card` cannot be deleted or deactivated; any other payment method can be permanently deleted only if it has zero historical usage across payments, refunds, and **external seller** collections, and otherwise must be archived/deactivated instead.
- [ ] Only authorized Admin/Manager roles can access and mutate the Filament Resource, respecting retail-safe wording and Arabic UI conventions.
