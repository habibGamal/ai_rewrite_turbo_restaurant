import { Order } from "@/types";
import { receiptNumber } from "@/helpers/receiptNumber";
import { usePage } from "@inertiajs/react";

const cell = "p-2 py-4 border border-solid border-black";

function shouldShowPaymentMethods(order: Order, pageProp?: boolean): boolean {
    return order.receiptPayment?.showPaymentMethods ?? pageProp ?? true;
}

function hasRenderablePaymentInfo(order: Order): boolean {
    const methods = order.receiptPayment?.methods ?? [];
    const unpaid = order.receiptPayment?.unpaid ?? order.payment_status === "pending";

    return methods.length > 0 || unpaid;
}

export default function ReceiptPaymentRows({ order }: { order: Order }) {
    const pageShow = (usePage().props as { showPaymentMethodsOnReceipt?: boolean })
        .showPaymentMethodsOnReceipt;

    if (!shouldShowPaymentMethods(order, pageShow)) {
        return null;
    }

    const methods = order.receiptPayment?.methods ?? [];

    if (methods.length > 0) {
        return (
            <>
                {methods.map((method) => (
                    <tr key={method.code}>
                        <td className={cell}>{method.label}</td>
                        <td className={cell}>{receiptNumber(method.amount)}</td>
                    </tr>
                ))}
            </>
        );
    }

    const unpaid = order.receiptPayment?.unpaid ?? order.payment_status === "pending";

    if (unpaid) {
        return (
            <tr>
                <td colSpan={2} className={`${cell} text-center`}>
                    غير مدفوع
                </td>
            </tr>
        );
    }

    return null;
}

export function ExternalReceiptPaymentTable({ order }: { order: Order }) {
    const pageShow = (usePage().props as { showPaymentMethodsOnReceipt?: boolean })
        .showPaymentMethodsOnReceipt;

    if (!shouldShowPaymentMethods(order, pageShow) || !hasRenderablePaymentInfo(order)) {
        return null;
    }

    return (
        <table className="mt-4 w-full table-fixed border-collapse border-solid border border-black">
            <tbody>
                <ReceiptPaymentRows order={order} />
            </tbody>
        </table>
    );
}
