import type { Order, OrderItemData, PaymentMethodOption } from '@/types';

export type TaxRatesMap = Record<number | string, number>;

export interface OrderTotals {
  subTotal: number;
  equipment: number;
  tax: number;
  service: number;
  discount: number;
  /** Custom fee lines; added after service and discount, which stay on items. */
  fees: number;
  total: number;
}

export interface LineTaxCalculation {
  lineGross: number;
  itemDiscount: number;
  lineNetAfterItemDiscount: number;
  orderDiscountShare: number;
  taxBase: number;
  taxRate: number;
  taxAmount: number;
}

/**
 * Round half away from zero to 2 decimals, matching PHP `round($value, 2)`
 * (including decimal halves like `33.335` -> `33.34`).
 */
export const round2 = (value: number): number => {
  if (!Number.isFinite(value) || value === 0) {
    return 0;
  }

  const sign = value < 0 ? -1 : 1;
  const abs = Math.abs(value);
  if (abs < 1e-6) {
    return 0;
  }

  const normalized = Number(abs.toPrecision(14));
  const str = normalized.toString();
  const shifted =
    str.includes('e') || str.includes('E')
      ? normalized * 100
      : Number(`${str}e+2`);

  return sign * Number(`${Math.round(shifted)}e-2`);
};

/**
 * Per-line tax calculation mirroring `App\Services\Orders\OrderCalculationService::calculateAndApplyItemTaxes`.
 * Parity cases live in `tests/fixtures/tax-calculation-cases.json` — the two must change together.
 */
export const calculateLineTaxes = (
  order: Pick<Order, 'discount' | 'temp_discount_percent'>,
  orderItems: OrderItemData[],
  taxRates: TaxRatesMap = {}
): {
  subTotal: number;
  discount: number;
  tax: number;
  lines: LineTaxCalculation[];
} => {
  const subTotal = orderItems.reduce(
    (acc, item) => acc + item.price * item.quantity,
    0
  );

  const lineInputs = orderItems.map((item) => {
    const lineGross = Math.max(0, Number(item.price) * Number(item.quantity));
    let rawItemDiscount = 0;

    if (item.item_discount_type === 'percent' && item.item_discount_percent) {
      rawItemDiscount = lineGross * (Number(item.item_discount_percent) / 100);
    } else {
      rawItemDiscount = Number(item.item_discount ?? 0);
    }

    const itemDiscount = Math.min(Math.max(0, rawItemDiscount), lineGross);
    const lineNetAfterItemDiscount = Math.max(0, lineGross - itemDiscount);

    return {
      item,
      lineGross,
      itemDiscount,
      lineNetAfterItemDiscount,
    };
  });

  const hasItemDiscounts = lineInputs.some((line) => line.itemDiscount > 0);

  let discount = 0;
  if (hasItemDiscounts) {
    discount = lineInputs.reduce((acc, line) => acc + line.itemDiscount, 0);
  } else {
    const tempPercent = Number(order.temp_discount_percent ?? 0);
    if (tempPercent > 0) {
      discount = subTotal * (Math.min(Math.max(0, tempPercent), 100) / 100);
    } else {
      discount = Math.min(Math.max(0, Number(order.discount ?? 0)), Math.max(0, subTotal));
    }
  }

  const netSum = lineInputs.reduce(
    (acc, line) => acc + line.lineNetAfterItemDiscount,
    0
  );
  const orderLevelDiscount = hasItemDiscounts ? 0 : discount;

  let taxSum = 0;
  const lines: LineTaxCalculation[] = lineInputs.map((line) => {
    const orderDiscountShare =
      netSum > 0
        ? (orderLevelDiscount * line.lineNetAfterItemDiscount) / netSum
        : 0;
    const taxBase = Math.max(0, line.lineNetAfterItemDiscount - orderDiscountShare);
    const categoryId = line.item.category_id ?? line.item.product?.category_id ?? null;
    const rawRate =
      categoryId !== null && categoryId !== undefined
        ? Number((taxRates as Record<string, number>)[String(categoryId)] ?? 0)
        : 0;
    const taxRate = round2(Number.isFinite(rawRate) ? rawRate : 0);
    const taxAmount = round2((taxBase * taxRate) / 100);

    taxSum += taxAmount;

    return {
      lineGross: line.lineGross,
      itemDiscount: line.itemDiscount,
      lineNetAfterItemDiscount: line.lineNetAfterItemDiscount,
      orderDiscountShare,
      taxBase,
      taxRate,
      taxAmount,
    };
  });

  return {
    subTotal,
    discount,
    tax: round2(taxSum),
    lines,
  };
};

export const calculateOrderTotals = (
  order: Order,
  orderItems: OrderItemData[],
  taxRates: TaxRatesMap = {}
): OrderTotals => {
  const { subTotal, discount, tax } = calculateLineTaxes(
    order,
    orderItems,
    taxRates
  );

  let service = 0;
  if (order.display?.chargesService) {
    service = subTotal * order.service_rate!;
  } else if (order.display?.chargesDeliveryFee) {
    service = Number(order.customer?.delivery_cost ?? 0);
  }

  // Custom fees and equipment are saved on the server as soon as they are
  // added; service and discount never apply to them.
  const fees = Number(order.fees_total ?? 0) || 0;
  const equipment = Number(order.equipment_total ?? 0) || 0;

  const total = Math.ceil(subTotal + tax + service - discount + fees + equipment);

  return {
    subTotal,
    equipment,
    tax,
    service,
    discount,
    fees,
    total,
  };
};

export const formatCurrency = (amount: number): string => {
    try {
        return `${Number(amount).toFixed(1)} ج.م`;
    } catch (error) {
        console.error('Error formatting currency:', error);
        return '0.0 ج.م';
    }
};

export const getOrderStatusConfig = (status: string) => {
  switch (status) {
    case 'processing':
      return {
        color: 'green',
        text: 'تحت التشغيل',
      };
    case 'completed':
      return {
        color: 'grey',
        text: 'مكتمل',
      };
    case 'cancelled':
      return {
        color: 'red',
        text: 'ملغي',
      };
    default:
      return {
        color: 'default',
        text: status,
      };
  }
};

export const getPaymentMethodLabel = (
  method: string,
  methods?: { code: string; label: string }[]
): string => {
  const configured = methods?.find((item) => item.code === method);
  if (configured) {
    return configured.label;
  }

  const labels: Record<string, string> = {
    cash: 'كاش',
    card: 'فيزا',
    talabat_card: 'فيزا طلبات',
  };
  return labels[method] || method;
};

export const FALLBACK_PAYMENT_METHODS: PaymentMethodOption[] = [
  { code: 'cash', label: 'كاش', sort_order: 1, is_cash: true, order_type_codes: [] },
  { code: 'card', label: 'فيزا', sort_order: 2, is_cash: false, order_type_codes: [] },
];

export const pickDefaultPaymentMethodCode = (
  methods: { code: string }[]
): string => methods.find((m) => m.code === 'cash')?.code ?? methods[0]?.code ?? '';

export const filterPaymentMethodsForOrderType = <
  T extends { sort_order: number; order_type_codes: string[] }
>(
  methods: T[],
  orderTypeCode?: string | null
): T[] => {
  return [...methods]
    .filter(
      (method) =>
        !orderTypeCode ||
        method.order_type_codes.length === 0 ||
        method.order_type_codes.includes(orderTypeCode)
    )
    .sort((a, b) => a.sort_order - b.sort_order);
};
