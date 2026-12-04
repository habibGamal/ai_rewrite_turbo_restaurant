/**
 * Format an amount for printed receipts like the Blade `receipt_number()` helper:
 * two decimals minus a ".00" tail (20 not 20.00, 12.50 stays).
 */
export function receiptNumber(value: number | string | null | undefined): string {
    const formatted = (Number(value) || 0)
        .toLocaleString("en-US", { minimumFractionDigits: 2, maximumFractionDigits: 2 })
        .replace(/\.00$/, "");

    return formatted === "-0" ? "0" : formatted;
}
