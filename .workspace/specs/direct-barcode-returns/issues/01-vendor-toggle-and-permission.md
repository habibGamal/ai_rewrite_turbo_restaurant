# 01: Vendor Console toggle and order.direct_return permission

**What to build:** Allow the hidden vendor account (god mode) in Vendor Console to enable or disable **Direct Barcode Return** («مرتجع بدون فاتورة») as its own optional feature that strictly depends on the main **Returns** feature being active, while gating cashier usage behind a new `order.direct_return` permission (not granted to cashiers by default) and exposing both flags to the POS frontend.

**Blocked by:** None (can start immediately)

**Status:** done

- [x] Vendor Console shows the Direct Barcode Return toggle only when Returns is enabled, and refuses enabling it while Returns is off
- [x] Disabling Returns automatically disables Direct Barcode Return in the same transaction and records both changes in the feature-flag audit log
- [x] `order.direct_return` permission is registered in the permissions catalog under POS permissions, hidden when the feature is off, and not seeded to the default cashier role
- [x] Inertia shared feature props and Direct Sale tab permissions expose both the feature flag and `order.direct_return` permission state
