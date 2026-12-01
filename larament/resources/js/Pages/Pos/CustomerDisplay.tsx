import React, { useEffect, useMemo, useState } from "react";
import { Head } from "@inertiajs/react";

import type { PaymentMethodOption } from "@/types";
import {
    filterPaymentMethodsForOrderType,
    formatCurrency,
} from "@/utils/orderCalculations";
import {
    CustomerDisplayState,
    readCustomerDisplay,
    subscribeCustomerDisplay,
} from "@/lib/customerDisplay";

interface CustomerDisplayProps {
    shopName: string;
    paymentMethods?: PaymentMethodOption[];
}

/**
 * Full-screen page for the customer-facing monitor. Open it from the cashier
 * screen ("شاشة العميل") and drag the window to the second screen.
 */
export default function CustomerDisplay({
    shopName,
    paymentMethods = [],
}: CustomerDisplayProps) {
    const [state, setState] = useState<CustomerDisplayState>(() => readCustomerDisplay());

    useEffect(() => subscribeCustomerDisplay(setState), []);

    const activeOrderType =
        state.status === "cart" || state.status === "paid" ? state.orderType : undefined;

    const availableMethods = useMemo(
        () => filterPaymentMethodsForOrderType(paymentMethods, activeOrderType),
        [paymentMethods, activeOrderType]
    );

    const orderedPaidMethods = useMemo(() => {
        if (state.status !== "paid" || !state.payments || state.payments.length === 0) {
            return [];
        }

        const orderMap = new Map(availableMethods.map((m, idx) => [m.code, idx]));
        const allowedCodes = new Set(availableMethods.map((m) => m.code));
        const filtered =
            availableMethods.length > 0
                ? state.payments.filter((p) => allowedCodes.has(p.code))
                : state.payments;

        return [...filtered].sort(
            (a, b) => (orderMap.get(a.code) ?? Number.MAX_SAFE_INTEGER) - (orderMap.get(b.code) ?? Number.MAX_SAFE_INTEGER)
        );
    }, [state, availableMethods]);

    return (
        <div dir="rtl" className="min-h-screen bg-slate-900 text-white flex flex-col select-none">
            <Head title="شاشة العميل" />

            <header className="px-10 py-6 border-b border-slate-700 flex items-center justify-between">
                <h1 className="text-4xl font-bold m-0 text-white">{shopName}</h1>
                {state.status === "cart" && (
                    <span className="text-2xl text-slate-300">{state.lines.length} صنف</span>
                )}
            </header>

            {state.status === "cart" && state.lines.length > 0 ? (
                <main className="flex-1 flex flex-col">
                    <div className="flex-1 overflow-auto px-10 py-6">
                        <table className="w-full text-2xl">
                            <thead className="text-slate-400 text-xl">
                                <tr>
                                    <th className="text-right pb-4 font-normal">الصنف</th>
                                    <th className="text-center pb-4 font-normal">الكمية</th>
                                    <th className="text-left pb-4 font-normal">السعر</th>
                                    <th className="text-left pb-4 font-normal">الإجمالي</th>
                                </tr>
                            </thead>
                            <tbody>
                                {state.lines.map((line, index) => (
                                    <tr
                                        key={index}
                                        className={`border-t border-slate-800 ${
                                            index === state.lines.length - 1 ? "text-amber-300" : ""
                                        }`}
                                    >
                                        <td className="py-3">{line.name}</td>
                                        <td className="py-3 text-center" dir="ltr">
                                            {line.quantity}
                                        </td>
                                        <td className="py-3 text-left" dir="ltr">
                                            {formatCurrency(line.price)}
                                        </td>
                                        <td className="py-3 text-left" dir="ltr">
                                            {formatCurrency(line.total)}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>

                    <footer className="px-10 py-8 bg-slate-800 space-y-4">
                        <div className="grid grid-cols-3 gap-6 text-center">
                            <div>
                                <div className="text-xl text-slate-400">المجموع</div>
                                <div className="text-3xl" dir="ltr">
                                    {formatCurrency(state.subTotal)}
                                </div>
                            </div>
                            <div>
                                <div className="text-xl text-slate-400">الخصم</div>
                                <div className="text-3xl" dir="ltr">
                                    {formatCurrency(state.discount)}
                                </div>
                            </div>
                            <div>
                                <div className="text-xl text-slate-400">الإجمالي</div>
                                <div className="text-6xl font-bold text-emerald-400" dir="ltr">
                                    {formatCurrency(state.total)}
                                </div>
                            </div>
                        </div>
                        {availableMethods.length > 0 && (
                            <div className="pt-3 border-t border-slate-700 flex items-center justify-center gap-3 flex-wrap text-lg text-slate-300">
                                <span className="text-slate-400">طرق الدفع المتاحة:</span>
                                {availableMethods.map((method) => (
                                    <span
                                        key={method.code}
                                        className="px-3 py-1 rounded-full bg-slate-700/80 text-white"
                                    >
                                        {method.label}
                                    </span>
                                ))}
                            </div>
                        )}
                    </footer>
                </main>
            ) : state.status === "paid" ? (
                <main className="flex-1 flex flex-col items-center justify-center gap-8 text-center">
                    <div className="text-5xl font-bold text-emerald-400">شكراً لزيارتكم</div>
                    <div className="grid grid-cols-3 gap-12 text-3xl">
                        <div>
                            <div className="text-xl text-slate-400">الإجمالي</div>
                            <div dir="ltr">{formatCurrency(state.total)}</div>
                        </div>
                        <div>
                            <div className="text-xl text-slate-400">المدفوع</div>
                            <div dir="ltr">{formatCurrency(state.paid)}</div>
                        </div>
                        <div>
                            <div className="text-xl text-slate-400">الباقي</div>
                            <div className="text-5xl font-bold text-amber-300" dir="ltr">
                                {formatCurrency(state.change)}
                            </div>
                        </div>
                    </div>
                    {orderedPaidMethods.length > 0 && (
                        <div className="flex items-center justify-center gap-4 flex-wrap text-xl text-slate-200">
                            {orderedPaidMethods.map((payment) => (
                                <span
                                    key={payment.code}
                                    className="px-4 py-1.5 rounded-lg bg-slate-800 border border-slate-700"
                                >
                                    {payment.label}:{" "}
                                    <span dir="ltr">{formatCurrency(payment.amount)}</span>
                                </span>
                            ))}
                        </div>
                    )}
                    <div className="text-xl text-slate-500">فاتورة رقم {state.orderNumber}</div>
                </main>
            ) : (
                <main className="flex-1 flex items-center justify-center">
                    <div className="text-5xl text-slate-300">أهلاً بكم في {shopName}</div>
                </main>
            )}
        </div>
    );
}
