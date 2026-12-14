import { FeatureFlags, Order, OrderItemData } from "@/types";
import { receiptNumber } from "@/helpers/receiptNumber";
import { Code128Barcode } from "@/utils/code128";
import { usePage } from "@inertiajs/react";
import ExternalReceipt from "./ExternalReceipt";
import ReceiptPaymentRows, { ExternalReceiptPaymentTable } from "./ReceiptPaymentRows";
import { useReceiptOrderTitle, useTerms } from "@/lib/wording";

export default function ReceiptTemplate({
    order,
    orderItems,
    receiptFooter,
}: {
    order: Order;
    orderItems: OrderItemData[];
    receiptFooter: string;
}) {
    const terms = useTerms();
    const orderTitle = useReceiptOrderTitle(order.order_number);
    // The scannable reference only serves the returns screen.
    const pageProps = usePage().props as {
        features?: FeatureFlags;
        auth?: { user?: { email?: string } };
    };
    const returnsEnabled = Boolean(pageProps.features?.returns);
    const printedBy = pageProps.auth?.user?.email ?? order.user?.email;
    const hasExternalOrders = (order.receiptView?.external_orders?.length ?? 0) > 0;
    return (
        <div id="receipt" className="w-[500px] font-bold text-xl space-y-4">
            <img
                className="block mx-auto w-[50mm]"
                src="/images/logo.png"
                alt=""
            />
            <p className="text-5xl text-center">{orderTitle}</p>

            <p>الكابتن : {order.user?.email}</p>
            <p>الكاشير : {printedBy}</p>
            <p>
                تاريخ الطلب :{" "}
                {new Date(order.created_at).toLocaleString("ar-EG", { hour12: true })}
            </p>
            <p>
                تاريخ الطباعة :{" "}
                {new Date().toLocaleString("ar-EG", { hour12: true })}
            </p>
            <p>نوع الطلب : {order.display?.label ?? order.type}</p>
            {order.display?.showTable && (
                <p>{terms.tableNumber} : {order.dine_table_number}</p>
            )}
            {Boolean(order.guests_count) && (
                <p>عدد الأفراد : {order.guests_count}</p>
            )}
            {order.display?.showCustomer && (
                <>
                    <p>رقم الهاتف : {order.customer?.phone || "-"}</p>
                    <p>اسم العميل : {order.customer?.name || "-"}</p>
                </>
            )}
            {order.display?.showAddress && (
                <p>العنوان : {order.customer?.address || "-"}</p>
            )}
            {order.display?.showDriver && (
                <p>السائق : {order.driver?.name || "-"}</p>
            )}
            <table className="w-full mt-4 border-collapse border-solid border border-black">
                <thead>
                    <tr>
                        <th className="p-2 border border-solid border-black whitespace-nowrap">
                            المنتج
                        </th>
                        <th className="p-2 border border-solid border-black whitespace-nowrap">
                            الكمية
                        </th>
                        <th className="p-2 border border-solid border-black whitespace-nowrap">
                            السعر
                        </th>
                        <th className="p-2 border border-solid border-black whitespace-nowrap">
                            الاجمالي
                        </th>
                    </tr>
                </thead>
                <tbody>
                    {orderItems.map((item, index) => (
                        <tr key={index}>
                            <td className="px-2 py-4 border border-solid border-black">
                                {item.name}
                            </td>
                            <td className="px-2 border border-solid border-black whitespace-nowrap">
                                {item.quantity}
                            </td>
                            <td className="px-2 border border-solid border-black whitespace-nowrap">
                                {receiptNumber(item.price)}
                            </td>
                            <td className="px-2 border border-solid border-black whitespace-nowrap">
                                {receiptNumber(item.quantity * item.price)}
                            </td>
                        </tr>
                    ))}
                    {(order.receiptView?.equipment_lines ?? []).map((line, index) => (
                        <tr key={`equipment-${index}`}>
                            <td className="px-2 py-4 border border-solid border-black">
                                {line.name}
                            </td>
                            <td className="px-2 border border-solid border-black whitespace-nowrap">
                                {line.quantity}
                            </td>
                            <td className="px-2 border border-solid border-black whitespace-nowrap">
                                {receiptNumber(line.price)}
                            </td>
                            <td className="px-2 border border-solid border-black whitespace-nowrap">
                                {receiptNumber(line.total)}
                            </td>
                        </tr>
                    ))}
                </tbody>
            </table>
            <table className="mt-4 w-full table-fixed border-collapse border-solid border border-black">
                <tbody>
                    <tr>
                        <td className="p-2 py-4 border border-solid border-black">
                            اجمالي الطلب
                        </td>
                        <td className="p-2 py-4 border border-solid border-black">
                            {receiptNumber(order.sub_total)}
                        </td>
                    </tr>
                    <tr>
                        <td className="p-2 py-4 border border-solid border-black">
                            الخصم
                        </td>
                        <td className="p-2 py-4 border border-solid border-black">
                            {receiptNumber(order.discount)}
                        </td>
                    </tr>
                    {Number(order.service) !== 0 && (
                        <tr>
                            <td className="p-2 py-4 border border-solid border-black">
                                الخدمة
                            </td>
                            <td className="p-2 py-4 border border-solid border-black">
                                {receiptNumber(order.service)}
                            </td>
                        </tr>
                    )}
                    {Number(order.equipment_total ?? 0) > 0 && (
                        <tr>
                            <td className="p-2 py-4 border border-solid border-black">
                                المعدات
                            </td>
                            <td className="p-2 py-4 border border-solid border-black">
                                {receiptNumber(order.equipment_total)}
                            </td>
                        </tr>
                    )}
                    {(order.receiptView?.tax_lines ?? (Number(order.tax) > 0 ? [{ label: "الضريبة", amount: Number(order.tax) }] : [])).filter((taxLine) => Number(taxLine.amount) !== 0).map((taxLine, index) => (
                        <tr key={`tax-${index}`}>
                            <td className="p-2 py-4 border border-solid border-black">
                                {taxLine.label}
                            </td>
                            <td className="p-2 py-4 border border-solid border-black">
                                {receiptNumber(taxLine.amount)}
                            </td>
                        </tr>
                    ))}
                    {(order.fees ?? []).map((fee) => (
                        <tr key={`fee-${fee.id}`}>
                            <td className="p-2 py-4 border border-solid border-black">
                                {fee.name}
                            </td>
                            <td className="p-2 py-4 border border-solid border-black">
                                {receiptNumber(fee.amount)}
                            </td>
                        </tr>
                    ))}
                    <tr>
                        <td className="p-2 py-4 border border-solid border-black">
                            الاجمالي النهائي
                        </td>
                        <td className="p-2 py-4 border border-solid border-black">
                            {receiptNumber(order.total)}
                        </td>
                    </tr>
                    {order.payment_status === "partial_paid" && order.receiptPayment && (
                        <>
                            <tr>
                                <td className="p-2 py-4 border border-solid border-black">
                                    المدفوع
                                </td>
                                <td className="p-2 py-4 border border-solid border-black">
                                    {receiptNumber(order.receiptPayment.paid)}
                                </td>
                            </tr>
                            <tr>
                                <td className="p-2 py-4 border border-solid border-black">
                                    المتبقي
                                </td>
                                <td className="p-2 py-4 border border-solid border-black">
                                    {receiptNumber(order.receiptPayment.remaining)}
                                </td>
                            </tr>
                        </>
                    )}
                    {!hasExternalOrders && <ReceiptPaymentRows order={order} />}
                </tbody>
            </table>
            <ExternalReceipt receipt={order.receiptView} />
            {hasExternalOrders && <ExternalReceiptPaymentTable order={order} />}
            <div className="mt-4">
                {returnsEnabled && <Code128Barcode code={`#${order.id}`} />}
                <p className="text-center">
                    الرقم المرجعي: <span dir="ltr">#{order.id}</span>
                </p>
            </div>
            <p className="whitespace-pre-line  text-center">{receiptFooter}</p>
            <img
                className="block mx-auto w-[50mm] mt-4"
                src="/images/turbo.png"
                alt=""
            />
            <p className="text-xl text-center">Turbo Software Space</p>
            <p className="text-center">
                {" "}
                {new Date().toLocaleString("ar-EG", { hour12: true })}
            </p>
        </div>
    );
}
