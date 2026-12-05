# 05: Admin return screens, price-override visibility and documentation

**What to build:** Update the Filament admin Order Returns resource and Returns Report line table so unreferenced **Direct Barcode Return** («مرتجع بدون فاتورة») records display cleanly with price-override audit visibility, and update the user guide, developer handbook, and changelog.

**Blocked by:** 03: Editable per-piece return price and price-override audit, 04: Reporting aggregates, profit impact and sync support

**Status:** done

- [x] Order Returns list/view and the Returns Report lines table badge unreferenced returns as «مرتجع بدون فاتورة» without broken order links, and filter/search properly by product name and barcode
- [x] Returned items views display both default sell price and modified per-piece return price whenever a line's price was overridden
- [x] Arabic user guide (`docs/guide/returns.md`), developer docs (`docs/dev/money.md`, `docs/dev/permissions.md`), and `CHANGELOG.md` document the feature
