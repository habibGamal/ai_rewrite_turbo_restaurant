import React, { useEffect, useMemo, useReducer, useRef, useState } from "react";
import { usePage } from "@inertiajs/react";
import {
    Alert,
    Button,
    Descriptions,
    Divider,
    Empty,
    Input,
    InputNumber,
    Modal,
    Radio,
    Segmented,
    Select,
    Switch,
    Table,
    Tag,
    Typography,
    message,
} from "antd";
import type { InputRef } from "antd";
import { BarcodeOutlined, DeleteOutlined, SearchOutlined } from "@ant-design/icons";
import axios from "axios";
import type { PageProps, PaymentMethodOption, Product, User } from "@/types";
import { orderItemsReducer } from "@/utils/orderItemsReducer";
import {
    FALLBACK_PAYMENT_METHODS,
    filterPaymentMethodsForOrderType,
    formatCurrency,
    pickDefaultPaymentMethodCode,
} from "@/utils/orderCalculations";
import OrderItem from "@/Components/Orders/OrderItem";
import {
    Tenders,
    ZERO_TENDERS,
    cartTotals,
    errorMessage,
    itemsForApi,
    lineFromProduct,
    lookupProduct,
    newClientUuid,
} from "./instantCart";
import { parseScan } from "./keymap";
import { printReceipt } from "@/helpers/printTemplate";

interface ReturnLine {
    id: number;
    product_id: number;
    name: string;
    /** Sent only while product barcodes are on. */
    barcode?: string | null;
    quantity: number;
    price: number;
    returnable_quantity: number;
    unit_refund: number;
    /** What the customer paid for the whole line after discounts. */
    refundable: number;
    /** Already refunded on this line by earlier returns. */
    refunded: number;
    discounted: boolean;
    /** How refundable was reached, e.g. «100.00 × 2 = 200.00 − خصم الصنف 20.00 = 180.00». */
    explanation: string;
}

const round2 = (value: number) => Math.round(value * 100) / 100;

/** Same rule as the server: a share of the line, and the last units take what is left. */
const lineRefund = (line: ReturnLine, quantity: number): number => {
    if (quantity <= 0 || Number(line.quantity) <= 0) return 0;
    const left = Math.max(0, round2(Number(line.refundable) - Number(line.refunded)));
    if (quantity >= Number(line.returnable_quantity) - 0.0001) return left;
    return Math.min(left, round2((Number(line.refundable) * quantity) / Number(line.quantity)));
};

interface ReturnOrder {
    id: number;
    order_number: string | number;
    reference: string;
    created_at: string;
    age_days: number;
    too_old: boolean;
    age_blocked?: boolean;
    max_days?: number;
    total: number;
    items: ReturnLine[];
}

/** One of several receipts the typed number can mean (receipt numbers restart every shift). */
interface ReturnCandidate {
    id: number;
    order_number: number;
    reference: string;
    created_at: string;
    cashier: string | null;
    total: number;
    current_shift: boolean;
    too_old: boolean;
}

export interface ReturnResult {
    return: { id: number; total_refund: number };
    exchange_order: {
        id: number;
        order_number: string | number;
        sub_total: number;
        discount: number;
        total: number;
        paid: number;
        change: number;
        payment_status: string;
    } | null;
    net: number;
}

const WEIGHT_UNITS = ["kg", "كجم", "كيلوجرام"];
const isWeightUnit = (unit?: string): boolean => WEIGHT_UNITS.includes((unit ?? "").toLowerCase());

type ReturnMode = "receipt" | "barcode";

interface DirectReturnLine {
    product_id: number;
    name: string;
    barcode?: string | null;
    unit: string;
    quantity: number;
    default_unit_price: number;
    unit_price: number | null;
}

interface ReturnsModalProps {
    open: boolean;
    onClose: () => void;
    products: Product[];
    /** Big catalogues: fetches a scanned product the screen has not loaded yet. */
    resolveProduct?: (productId: number) => Promise<Product | null>;
    typeCode: string;
    paymentMethods?: PaymentMethodOption[];
    user: User;
    canReceiptReturn?: boolean;
    canDirectReturn?: boolean;
    /** order.return_without_restock: may mark a line as damaged (not back to stock). */
    canSkipRestock?: boolean;
    onDone: (result: ReturnResult) => void;
}

const formatDate = (value: string) =>
    new Date(value).toLocaleString("ar-EG", { dateStyle: "short", timeStyle: "short" });

export default function ReturnsModal({
    open,
    onClose,
    products,
    resolveProduct,
    typeCode,
    paymentMethods: paymentMethodsProp,
    user,
    canReceiptReturn = true,
    canDirectReturn = false,
    canSkipRestock = false,
    onDone,
}: ReturnsModalProps) {
    const pageProps = usePage<PageProps>().props;
    const pagePaymentMethods = pageProps.paymentMethods;
    const showProductBarcodes = Boolean(pageProps.features?.product_barcodes);
    const configuredMethods = paymentMethodsProp ?? pagePaymentMethods ?? FALLBACK_PAYMENT_METHODS;
    const refundMethods = useMemo(
        () => [...configuredMethods].sort((a, b) => a.sort_order - b.sort_order),
        [configuredMethods]
    );
    const exchangePayMethods = useMemo(
        () => filterPaymentMethodsForOrderType(configuredMethods, typeCode),
        [configuredMethods, typeCode]
    );
    const defaultRefundMethodCode = useMemo(
        () => pickDefaultPaymentMethodCode(refundMethods),
        [refundMethods]
    );
    const defaultPayMethodCode = useMemo(
        () => pickDefaultPaymentMethodCode(exchangePayMethods),
        [exchangePayMethods]
    );

    const defaultMode: ReturnMode = canReceiptReturn ? "receipt" : "barcode";
    const [mode, setMode] = useState<ReturnMode>(defaultMode);
    const [number, setNumber] = useState("");
    const [order, setOrder] = useState<ReturnOrder | null>(null);
    const [candidates, setCandidates] = useState<ReturnCandidate[]>([]);
    const [quantities, setQuantities] = useState<Record<number, number>>({});
    const [damaged, setDamaged] = useState<Record<number, boolean>>({});
    const [reason, setReason] = useState("");
    const [exchangeItems, dispatchExchange] = useReducer(orderItemsReducer, []);
    const [scan, setScan] = useState("");
    const [directScan, setDirectScan] = useState("");
    const [directLines, setDirectLines] = useState<DirectReturnLine[]>([]);
    const [payMethod, setPayMethod] = useState<string>(defaultPayMethodCode);
    const [refundMethod, setRefundMethod] = useState<string>(defaultRefundMethodCode);
    const [looking, setLooking] = useState(false);
    const [submitting, setSubmitting] = useState(false);
    const exchangeUuid = useRef<string>(newClientUuid());
    const directUuid = useRef<string>(newClientUuid());
    const numberRef = useRef<InputRef>(null);
    const directScanRef = useRef<InputRef>(null);

    const focusActiveInput = (targetMode: ReturnMode) => {
        setTimeout(() => {
            if (targetMode === "barcode") {
                directScanRef.current?.focus();
            } else {
                numberRef.current?.focus();
            }
        }, 0);
    };

    useEffect(() => {
        if (!open) return;

        if (!canReceiptReturn && canDirectReturn && mode !== "barcode") {
            setMode("barcode");
        } else if (canReceiptReturn && !canDirectReturn && mode !== "receipt") {
            setMode("receipt");
        }

        if (!exchangePayMethods.some((m) => m.code === payMethod)) {
            setPayMethod(defaultPayMethodCode);
        }

        if (!refundMethods.some((m) => m.code === refundMethod)) {
            setRefundMethod(defaultRefundMethodCode);
        }
    }, [open, canReceiptReturn, canDirectReturn, mode, exchangePayMethods, refundMethods, payMethod, refundMethod, defaultPayMethodCode, defaultRefundMethodCode]);

    const reset = () => {
        setMode(defaultMode);
        setNumber("");
        setOrder(null);
        setCandidates([]);
        setQuantities({});
        setDamaged({});
        setReason("");
        dispatchExchange({ type: "init", orderItems: [], user });
        setScan("");
        setDirectScan("");
        setDirectLines([]);
        setPayMethod(defaultPayMethodCode);
        setRefundMethod(defaultRefundMethodCode);
        exchangeUuid.current = newClientUuid();
        directUuid.current = newClientUuid();
    };

    const close = () => {
        reset();
        onClose();
    };

    const lookup = async (reference?: string) => {
        const value = (reference ?? number).trim();
        if (!value) return;
        setLooking(true);
        try {
            const { data } = await axios.get<{ order?: ReturnOrder; candidates?: ReturnCandidate[] }>(
                route("pos.instant-returns.lookup"),
                { params: { number: value } }
            );
            setOrder(data.order ?? null);
            setCandidates(data.candidates ?? []);
            setQuantities({});
            setDamaged({});
        } catch (error: any) {
            setOrder(null);
            setCandidates([]);
            message.error(
                error?.response?.status === 404
                    ? errorMessage(error, "لم يتم العثور على الفاتورة")
                    : errorMessage(error, "تعذر البحث عن الفاتورة")
            );
        } finally {
            setLooking(false);
        }
    };

    const addExchange = (product: Product, quantity: number) => {
        dispatchExchange({ type: "addScanned", product, quantity, user });
    };

    const onScan = async () => {
        const { quantity, code } = parseScan(scan);
        if (!code) return;
        setScan("");
        const result = await lookupProduct(code, products, resolveProduct);
        if (!result.ok) {
            if (result.message) message.warning(result.message);
            return;
        }
        addExchange(result.product, result.quantity * quantity);
    };

    const onDirectScan = async () => {
        const { quantity, code } = parseScan(directScan);
        if (!code) return;
        setDirectScan("");
        const result = await lookupProduct(code, products, resolveProduct, false);
        if (!result.ok) {
            if (result.message) message.warning(result.message);
            focusActiveInput("barcode");
            return;
        }
        if (result.product.type === "raw_material") {
            message.warning("لا يمكن إرجاع المواد الخام من نقطة البيع");
            focusActiveInput("barcode");
            return;
        }

        const addedQty = Math.round(result.quantity * quantity * 1000) / 1000;
        const sellPrice = round2(Number(result.product.price));

        setDirectLines((prev) => {
            const existing = prev.find((line) => line.product_id === result.product.id);
            if (existing) {
                return prev.map((line) =>
                    line.product_id === result.product.id
                        ? { ...line, quantity: Math.round((line.quantity + addedQty) * 1000) / 1000 }
                        : line
                );
            }

            return [
                ...prev,
                {
                    product_id: result.product.id,
                    name: result.product.name,
                    barcode: result.product.barcode ?? null,
                    unit: result.product.unit ?? "piece",
                    quantity: addedQty,
                    default_unit_price: sellPrice,
                    unit_price: sellPrice,
                },
            ];
        });
        focusActiveInput("barcode");
    };

    const directRefund = useMemo(
        () =>
            directLines.reduce(
                (sum, line) => sum + round2(Number(line.quantity || 0) * Number(line.unit_price || 0)),
                0
            ),
        [directLines]
    );

    const directLinesValid =
        directLines.length > 0 &&
        directLines.every(
            (line) =>
                Number(line.quantity) > 0 &&
                line.unit_price !== null &&
                Number.isFinite(line.unit_price) &&
                line.unit_price > 0
        );

    const submitDirect = async () => {
        if (directLines.length === 0) {
            message.warning("امسح باركود صنف واحد على الأقل");
            return;
        }
        if (!directLinesValid) {
            message.error("تأكد من صحة الكميات وأسعار الرد لكل صنف");
            return;
        }
        if (!refundMethod || !refundMethods.some((m) => m.code === refundMethod)) {
            message.error("اختر طريقة الرد");
            return;
        }

        setSubmitting(true);
        try {
            const { data } = await axios.post<ReturnResult & { duplicate?: boolean }>(
                route("pos.direct-returns.store"),
                {
                    client_uuid: directUuid.current,
                    type: typeCode,
                    reason: reason || undefined,
                    refund_method: refundMethod,
                    items: directLines.map((line) => ({
                        product_id: line.product_id,
                        quantity: line.quantity,
                        unit_price: Number(line.unit_price),
                    })),
                }
            );
            onDone(data);
            message.success(
                data.duplicate
                    ? "تم تسجيل هذا المرتجع مسبقاً"
                    : `تم المرتجع، يُرد للعميل ${formatCurrency(data.return.total_refund)}`
            );
            close();
        } catch (error: any) {
            message.error(errorMessage(error, "تعذر تسجيل المرتجع"));
        } finally {
            setSubmitting(false);
        }
    };

    const refund = useMemo(
        () =>
            (order?.items ?? []).reduce(
                (sum, line) => sum + lineRefund(line, quantities[line.id] ?? 0),
                0
            ),
        [order, quantities]
    );
    const exchangeTotal = exchangeItems.length > 0 ? cartTotals(exchangeItems, null).total : 0;
    const net = exchangeTotal - refund;
    const returnedLines = (order?.items ?? []).filter((line) => (quantities[line.id] ?? 0) > 0);

    const submit = async () => {
        if (!order) return;
        if (returnedLines.length === 0) {
            message.warning("اختر الكميات المرتجعة");
            return;
        }
        const tenders: Tenders = { ...ZERO_TENDERS };
        if (net > 0) {
            if (!payMethod || !exchangePayMethods.some((m) => m.code === payMethod)) {
                message.error("لا توجد طرق دفع متاحة لهذا النوع من الطلبات");
                return;
            }
            const selectedMethod = exchangePayMethods.find((m) => m.code === payMethod);
            // Cash rounds up (change is given back); non-cash methods pay the exact difference.
            tenders[payMethod] = selectedMethod?.is_cash || payMethod === "cash" ? Math.ceil(net) : Math.round(net * 100) / 100;
        }
        if (net < 0 && (!refundMethod || !refundMethods.some((m) => m.code === refundMethod))) {
            message.error("اختر طريقة الرد");
            return;
        }
        setSubmitting(true);
        try {
            const { data } = await axios.post<ReturnResult>(route("pos.instant-returns.store"), {
                order_id: order.id,
                reason: reason || undefined,
                items: returnedLines.map((line) => ({
                    order_item_id: line.id,
                    quantity: quantities[line.id],
                    ...(canSkipRestock && damaged[line.id] ? { restocked: false } : {}),
                })),
                exchange:
                    exchangeItems.length > 0
                        ? { client_uuid: exchangeUuid.current, type: typeCode, items: itemsForApi(exchangeItems) }
                        : undefined,
                tenders,
                refund_method: net < 0 ? refundMethod : undefined,
                // The exchange receipt is sent separately, so the cashier never waits for the printer.
                print: false,
            });
            if (data.exchange_order) printReceipt(data.exchange_order.id);
            onDone(data);
            message.success(
                data.net < 0
                    ? `تم المرتجع، يُرد للعميل ${formatCurrency(-data.net)}`
                    : data.net > 0
                      ? `تم الاستبدال، دفع العميل ${formatCurrency(data.net)}`
                      : "تم المرتجع"
            );
            close();
        } catch (error: any) {
            message.error(errorMessage(error, "تعذر تسجيل المرتجع"));
        } finally {
            setSubmitting(false);
        }
    };

    return (
        <Modal
            title={mode === "barcode" && !canReceiptReturn ? "مرتجع بدون فاتورة" : "مرتجع / استبدال"}
            open={open}
            onCancel={close}
            width={1000}
            destroyOnClose
            afterOpenChange={(visible) => visible && focusActiveInput(mode)}
            okText="تأكيد"
            cancelText="إلغاء"
            onOk={mode === "barcode" ? submitDirect : submit}
            okButtonProps={{
                loading: submitting,
                disabled:
                    mode === "barcode"
                        ? !directLinesValid || refundMethods.length === 0
                        : !order ||
                          order.age_blocked ||
                          returnedLines.length === 0 ||
                          (net > 0 && exchangePayMethods.length === 0) ||
                          (net < 0 && refundMethods.length === 0),
            }}
        >
            {canReceiptReturn && canDirectReturn && (
                <Segmented<ReturnMode>
                    block
                    className="mb-4"
                    value={mode}
                    onChange={(value) => {
                        setMode(value);
                        focusActiveInput(value);
                    }}
                    options={[
                        { label: "مرتجع بفاتورة", value: "receipt" },
                        { label: "مرتجع بدون فاتورة", value: "barcode" },
                    ]}
                />
            )}

            {mode === "barcode" ? (
                <>
                    <div className="flex gap-2 mb-4">
                        <Input
                            ref={directScanRef}
                            size="large"
                            prefix={<BarcodeOutlined />}
                            placeholder="امسح باركود القطعة أو اكتب الكود (3* للكمية)"
                            value={directScan}
                            onChange={(e) => setDirectScan(e.target.value)}
                            onPressEnter={() => void onDirectScan()}
                            data-testid="direct-return-scan"
                        />
                        <Button size="large" type="primary" onClick={() => void onDirectScan()}>
                            إضافة
                        </Button>
                    </div>

                    {directLines.length === 0 ? (
                        <Empty image={Empty.PRESENTED_IMAGE_SIMPLE} description="امسح باركود الأصناف المراد إرجاعها" />
                    ) : (
                        <Table<DirectReturnLine>
                            size="small"
                            rowKey="product_id"
                            pagination={false}
                            dataSource={directLines}
                            columns={[
                                {
                                    title: "الصنف",
                                    dataIndex: "name",
                                    render: (name: string, line) => (
                                        <>
                                            {name}
                                            {showProductBarcodes && line.barcode ? (
                                                <Typography.Text type="secondary" className="block text-xs" dir="ltr">
                                                    {line.barcode}
                                                </Typography.Text>
                                            ) : null}
                                        </>
                                    ),
                                },
                                {
                                    title: "الكمية",
                                    render: (_, line) => {
                                        const weight = isWeightUnit(line.unit);
                                        return (
                                            <InputNumber
                                                min={weight ? 0.001 : 1}
                                                step={weight ? 0.5 : 1}
                                                precision={weight ? 3 : 0}
                                                value={line.quantity}
                                                onChange={(value) => {
                                                    const next = Number(value);
                                                    if (!Number.isFinite(next) || next <= 0) return;
                                                    setDirectLines((prev) =>
                                                        prev.map((item) =>
                                                            item.product_id === line.product_id
                                                                ? { ...item, quantity: next }
                                                                : item
                                                        )
                                                    );
                                                }}
                                            />
                                        );
                                    },
                                },
                                {
                                    title: "سعر الرد للقطعة",
                                    render: (_, line) => {
                                        const modified =
                                            line.unit_price !== null &&
                                            Math.abs(line.unit_price - line.default_unit_price) > 0.004;
                                        return (
                                            <div>
                                                <InputNumber
                                                    min={0.01}
                                                    step={1}
                                                    precision={2}
                                                    status={line.unit_price === null || line.unit_price <= 0 ? "error" : undefined}
                                                    value={line.unit_price}
                                                    onChange={(value) => {
                                                        const parsed = value === null ? null : Number(value);
                                                        setDirectLines((prev) =>
                                                            prev.map((item) =>
                                                                item.product_id === line.product_id
                                                                    ? { ...item, unit_price: parsed }
                                                                    : item
                                                            )
                                                        );
                                                    }}
                                                />
                                                {modified && (
                                                    <div className="text-xs text-amber-600 mt-1 flex items-center gap-1">
                                                        <span>سعر البيع: {formatCurrency(line.default_unit_price)}</span>
                                                        <Button
                                                            type="link"
                                                            size="small"
                                                            className="!p-0 !h-auto text-xs"
                                                            onClick={() =>
                                                                setDirectLines((prev) =>
                                                                    prev.map((item) =>
                                                                        item.product_id === line.product_id
                                                                            ? { ...item, unit_price: item.default_unit_price }
                                                                            : item
                                                                    )
                                                                )
                                                            }
                                                        >
                                                            إعادة
                                                        </Button>
                                                    </div>
                                                )}
                                            </div>
                                        );
                                    },
                                },
                                {
                                    title: "قيمة الرد",
                                    render: (_, line) =>
                                        formatCurrency(round2(Number(line.quantity || 0) * Number(line.unit_price || 0))),
                                },
                                {
                                    title: "",
                                    width: 48,
                                    render: (_, line) => (
                                        <Button
                                            type="text"
                                            danger
                                            icon={<DeleteOutlined />}
                                            onClick={() =>
                                                setDirectLines((prev) =>
                                                    prev.filter((item) => item.product_id !== line.product_id)
                                                )
                                            }
                                        />
                                    ),
                                },
                            ]}
                        />
                    )}

                    <Input.TextArea
                        className="mt-4"
                        placeholder="سبب المرتجع (اختياري)"
                        value={reason}
                        onChange={(e) => setReason(e.target.value)}
                        autoSize={{ minRows: 1, maxRows: 3 }}
                    />

                    <Descriptions
                        className="mt-4"
                        bordered
                        column={1}
                        items={[
                            { key: "refund", label: "إجمالي المرتجع", children: formatCurrency(directRefund) },
                            { key: "net", label: "يُرد للعميل", children: formatCurrency(directRefund) },
                        ]}
                    />

                    <div className="mt-4">
                        <Typography.Text className="ml-2">طريقة الرد:</Typography.Text>
                        <Radio.Group value={refundMethod} onChange={(e) => setRefundMethod(e.target.value)}>
                            {refundMethods.map((method) => (
                                <Radio key={method.code} value={method.code}>
                                    {method.label}
                                </Radio>
                            ))}
                        </Radio.Group>
                    </div>
                </>
            ) : (
                <>
            <div className="flex gap-2 mb-4">
                <Input
                    ref={numberRef}
                    size="large"
                    prefix={<BarcodeOutlined />}
                    placeholder="رقم الفاتورة أو امسح باركود الإيصال"
                    value={number}
                    onChange={(e) => setNumber(e.target.value)}
                    onPressEnter={() => lookup()}
                />
                <Button size="large" type="primary" icon={<SearchOutlined />} loading={looking} onClick={() => lookup()}>
                    بحث
                </Button>
            </div>

            {!order && candidates.length > 0 ? (
                <>
                    <Alert
                        className="mb-2"
                        type="info"
                        showIcon
                        message="يوجد أكثر من فاتورة بهذا الرقم، اختر الفاتورة الصحيحة"
                    />
                    <Table<ReturnCandidate>
                        size="small"
                        rowKey="id"
                        pagination={false}
                        dataSource={candidates}
                        onRow={(candidate) => ({
                            onClick: () => lookup(candidate.reference),
                            style: { cursor: "pointer" },
                        })}
                        columns={[
                            {
                                title: "المرجع",
                                dataIndex: "reference",
                                render: (value: string, candidate) => (
                                    <span dir="ltr">
                                        {value}
                                        {candidate.current_shift && (
                                            <Tag color="green" className="ms-2">
                                                الوردية الحالية
                                            </Tag>
                                        )}
                                    </span>
                                ),
                            },
                            { title: "رقم الفاتورة", dataIndex: "order_number" },
                            { title: "التاريخ", dataIndex: "created_at", render: formatDate },
                            { title: "الكاشير", dataIndex: "cashier", render: (value) => value ?? "-" },
                            {
                                title: "الإجمالي",
                                dataIndex: "total",
                                render: (value: number, candidate) => (
                                    <>
                                        {formatCurrency(Number(value))}
                                        {candidate.too_old && (
                                            <Tag color="orange" className="ms-2">
                                                أقدم من الحد
                                            </Tag>
                                        )}
                                    </>
                                ),
                            },
                            {
                                title: "",
                                render: (_, candidate) => (
                                    <Button size="small" type="link" onClick={() => lookup(candidate.reference)}>
                                        اختيار
                                    </Button>
                                ),
                            },
                        ]}
                    />
                </>
            ) : !order ? (
                <Empty image={Empty.PRESENTED_IMAGE_SIMPLE} description="ابحث برقم الفاتورة أو امسح باركود الإيصال" />
            ) : (
                <>
                    <Typography.Title level={5} className="mt-0">
                        فاتورة #{order.order_number} · <span dir="ltr">{order.reference}</span> ·{" "}
                        {formatCurrency(Number(order.total))} · {formatDate(order.created_at)}
                    </Typography.Title>
                    {order.too_old && (
                        <Alert
                            className="mb-2"
                            type={order.age_blocked ? "error" : "warning"}
                            showIcon
                            message={
                                order.age_blocked
                                    ? `الطلب عمره ${order.age_days} يوم وأقصى مدة للمرتجع ${order.max_days} يوم، ولا تملك صلاحية مرتجع الطلبات القديمة`
                                    : `الطلب عمره ${order.age_days} يوم، أقدم من أقصى مدة للمرتجع (${order.max_days} يوم)`
                            }
                        />
                    )}
                    <Table<ReturnLine>
                        size="small"
                        rowKey="id"
                        pagination={false}
                        dataSource={order.items}
                        columns={[
                            {
                                title: "الصنف",
                                dataIndex: "name",
                                render: (name: string, line) => (
                                    <>
                                        {name}
                                        {line.barcode ? (
                                            <Typography.Text type="secondary" className="block text-xs" dir="ltr">
                                                {line.barcode}
                                            </Typography.Text>
                                        ) : null}
                                    </>
                                ),
                            },
                            { title: "الكمية", dataIndex: "quantity" },
                            { title: "قابل للرد", dataIndex: "returnable_quantity" },
                            {
                                title: "سعر الرد للوحدة",
                                dataIndex: "unit_refund",
                                render: (value: number, line) => (
                                    <>
                                        {formatCurrency(Number(value))}
                                        {line.discounted && (
                                            <Tag color="gold" className="ms-1">
                                                بعد الخصم
                                            </Tag>
                                        )}
                                        <div className="text-xs text-gray-500" dir="rtl">
                                            {line.explanation}
                                        </div>
                                    </>
                                ),
                            },
                            {
                                title: "كمية المرتجع",
                                render: (_, line) => (
                                    <InputNumber
                                        min={0}
                                        max={Number(line.returnable_quantity)}
                                        disabled={Number(line.returnable_quantity) <= 0}
                                        value={quantities[line.id] ?? 0}
                                        onChange={(value) =>
                                            setQuantities((prev) => ({ ...prev, [line.id]: Number(value || 0) }))
                                        }
                                    />
                                ),
                            },
                            {
                                title: "قيمة الرد",
                                render: (_, line) => formatCurrency(lineRefund(line, quantities[line.id] ?? 0)),
                            },
                            ...(canSkipRestock
                                ? [
                                      {
                                          title: "يرجع للمخزن",
                                          render: (_: unknown, line: ReturnLine) => (
                                              <Switch
                                                  checked={!damaged[line.id]}
                                                  checkedChildren="نعم"
                                                  unCheckedChildren="تالف"
                                                  disabled={(quantities[line.id] ?? 0) <= 0}
                                                  onChange={(checked) =>
                                                      setDamaged((prev) => ({ ...prev, [line.id]: !checked }))
                                                  }
                                              />
                                          ),
                                      },
                                  ]
                                : []),
                        ]}
                    />

                    <Typography.Text type="secondary" className="block mt-1 text-xs">
                        قيمة الرد = ما دفعه العميل في الصنف: خصم الصنف يخص الصنف وحده، وخصم الفاتورة يوزع على الأصناف بنسبة قيمتها.
                    </Typography.Text>

                    <Divider orientation="right">أصناف الاستبدال (اختياري)</Divider>
                    <div className="grid grid-cols-2 gap-2 mb-2">
                        <Input
                            prefix={<BarcodeOutlined />}
                            placeholder="امسح الباركود (3* للكمية)"
                            value={scan}
                            onChange={(e) => setScan(e.target.value)}
                            onPressEnter={onScan}
                        />
                        <Select<number>
                            showSearch
                            placeholder="بحث عن صنف"
                            value={null as unknown as number}
                            optionFilterProp="label"
                            options={products.map((product) => ({
                                value: product.id,
                                label: `${product.name}${product.barcode ? ` - ${product.barcode}` : ""}`,
                            }))}
                            onSelect={(id: number) => {
                                const product = products.find((p) => p.id === id);
                                if (product) addExchange(product, 1);
                            }}
                        />
                    </div>
                    {exchangeItems.map((item) => (
                        <OrderItem
                            key={item.product_id}
                            orderItem={item}
                            dispatch={dispatchExchange}
                            user={user}
                            typeCode={typeCode}
                        />
                    ))}

                    <Input.TextArea
                        className="mt-4"
                        placeholder="سبب المرتجع (اختياري)"
                        value={reason}
                        onChange={(e) => setReason(e.target.value)}
                        autoSize={{ minRows: 1, maxRows: 3 }}
                    />

                    <Descriptions
                        className="mt-4"
                        bordered
                        column={1}
                        items={[
                            { key: "refund", label: "قيمة المرتجع", children: formatCurrency(refund) },
                            { key: "exchange", label: "قيمة الاستبدال", children: formatCurrency(exchangeTotal) },
                            {
                                key: "net",
                                label: net > 0 ? "يدفع العميل" : net < 0 ? "يُرد للعميل" : "الصافي",
                                children: formatCurrency(Math.abs(net)),
                            },
                        ]}
                    />

                    {net > 0 && (
                        <div className="mt-4">
                            <Typography.Text className="ml-2">طريقة الدفع:</Typography.Text>
                            {exchangePayMethods.length === 0 ? (
                                <Alert
                                    type="warning"
                                    showIcon
                                    className="mt-2"
                                    message="لا توجد طرق دفع متاحة لهذا النوع من الطلبات"
                                />
                            ) : (
                                <Radio.Group value={payMethod} onChange={(e) => setPayMethod(e.target.value)}>
                                    {exchangePayMethods.map((method) => (
                                        <Radio key={method.code} value={method.code}>
                                            {method.label}
                                        </Radio>
                                    ))}
                                </Radio.Group>
                            )}
                        </div>
                    )}
                    {net < 0 && (
                        <div className="mt-4">
                            <Typography.Text className="ml-2">طريقة الرد:</Typography.Text>
                            <Radio.Group value={refundMethod} onChange={(e) => setRefundMethod(e.target.value)}>
                                {refundMethods.map((method) => (
                                    <Radio key={method.code} value={method.code}>
                                        {method.label}
                                    </Radio>
                                ))}
                            </Radio.Group>
                        </div>
                    )}
                    {exchangeItems.length > 0 && (
                        <Alert
                            className="mt-4"
                            type="info"
                            showIcon
                            message="أصناف الاستبدال تُباع بسعرها الحالي في نفس العملية"
                        />
                    )}
                </>
            )}
                </>
            )}
        </Modal>
    );
}
