import type { User } from '@/types';

export const APPLY_DISCOUNT_PERMISSION = 'order.apply_discount';
export const DISCOUNT_TYPE_PERMISSION_PREFIX = 'order.discount.type.';

/**
 * Whether the user may discount an order of this type: the general
 * `order.apply_discount` switch plus the type's own permission.
 * Admins (and the vendor) pass, like the server's Gate::before.
 */
export function canDiscountOn(user: User | null | undefined, typeCode: string | null | undefined): boolean {
    if (!user || !typeCode) {
        return false;
    }

    if (user.isAdmin || user.roles?.includes('admin')) {
        return true;
    }

    const permissions = user.permissions ?? [];

    return (
        permissions.includes(APPLY_DISCOUNT_PERMISSION) &&
        permissions.includes(DISCOUNT_TYPE_PERMISSION_PREFIX + typeCode)
    );
}
