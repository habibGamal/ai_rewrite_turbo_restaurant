import React, { useEffect, useMemo, useRef, useState } from "react";
import {
    Alert,
    Modal,
    Form,
    InputNumber,
    Radio,
    Button,
    Typography,
    Descriptions,
    Checkbox,
    message,
} from "antd";
import { router, usePage } from "@inertiajs/react";
import { Order, OrderItemData, PageProps, PaymentMethodOption } from "@/types";
import {
    FALLBACK_PAYMENT_METHODS,
    TaxRatesMap,
    calculateOrderTotals,
    filterPaymentMethodsForOrderType,
    formatCurrency,
    pickDefaultPaymentMethodCode,
} from "@/utils/orderCalculations";
import useLoading from "@/hooks/useLoading";

export type PaymentTenders = Record<string, number>;

/** Cart mode: pay a client-side cart (instant sale) instead of a saved order. */
export interface PaymentCart {
    typeCode?: string;
    total: number;
    subTotal?: number;
    tax?: number;
    discount?: number;
    credit?: {
        allow_partial_payment: boolean;
        allow_pay_later: boolean;
        require_customer_for_credit: boolean;
    };
}

interface PaymentModalProps {
    open: boolean;
    onCancel: () => void;
    order?: Order;
    orderItems?: OrderItemData[];
    orderTypeCode?: string;
    taxRates?: TaxRatesMap;
    paymentMethods?: PaymentMethodOption[];
    /** Cart mode: when set, nothing is posted here; onConfirm receives the tenders. */
    cart?: PaymentCart;
    /** Cart mode: resolve true to close the modal, false to keep it open (e.g. on 422). */
    onConfirm?: (tenders: PaymentTenders, print: boolean) => Promise<boolean> | boolean;
    mode?: "complete" | "collect";
    paidAmount?: number;
    remainingAmount?: number;
    guestDue?: number;
    credit?: {
        allow_partial_payment: boolean;
        allow_pay_later: boolean;
        require_customer_for_credit: boolean;
    };
}

export default function PaymentModal({
    open,
    onCancel,
    order,
    orderItems,
    orderTypeCode,
    taxRates,
    paymentMethods: paymentMethodsProp,
    mode = "complete",
    paidAmount = 0,
    remainingAmount = 0,
    guestDue,
    credit,
    cart,
    onConfirm,
}: PaymentModalProps) {
    const isCart = Boolean(cart);
    const pageProps = usePage<PageProps>().props;
    const taxRulesEnabled = Boolean(pageProps.features?.tax_rules);
    const effectiveTaxRates: TaxRatesMap = taxRulesEnabled ? (taxRates ?? pageProps.taxRates ?? {}) : {};
    const pagePaymentMethods = pageProps.paymentMethods;
    const configuredMethods = paymentMethodsProp ?? pagePaymentMethods ?? FALLBACK_PAYMENT_METHODS;
    const effectiveOrderType = orderTypeCode ?? cart?.typeCode ?? order?.type;
    const availableMethods = useMemo(
        () => filterPaymentMethodsForOrderType(configuredMethods, effectiveOrderType),
        [configuredMethods, effectiveOrderType]
    );
    const defaultMethodCode = useMemo(
        () => pickDefaultPaymentMethodCode(availableMethods),
        [availableMethods]
    );

    const paidInputRef = useRef<HTMLInputElement>(null);
    const [printReceipt, setPrintReceipt] = useState<boolean>(true);
    const [onePaymentForm] = Form.useForm();
    const [multiPaymentForm] = Form.useForm();
    const [paymentMethod, setPaymentMethod] = useState<
        "one_payment" | "multi_payment"
    >("one_payment");
    const [remaining, setRemaining] = useState<number>(0);
    const [printCollection, setPrintCollection] = useState<boolean>(false);

    const creditSettings = credit ?? cart?.credit ?? order?.credit;
    const allowPartial = Boolean(creditSettings?.allow_partial_payment);
    const allowPayLater = Boolean(creditSettings?.allow_pay_later);

    const totals = cart
        ? {
              subTotal: cart.subTotal ?? cart.total,
              tax: taxRulesEnabled ? (cart.tax ?? 0) : 0,
              service: 0,
              discount: cart.discount ?? 0,
              fees: 0,
              total: cart.total,
          }
        : calculateOrderTotals(order!, orderItems ?? [], effectiveTaxRates);
    const due = mode === "collect" ? remainingAmount : guestDue ?? Math.ceil(totals.total);

    const { loading, finish, start } = useLoading();

    useEffect(() => {
        if (!open) return;

        const currentSelected = onePaymentForm.getFieldValue("payment_method");
        const stillAllowed = availableMethods.some((m) => m.code === currentSelected);
        if (!stillAllowed) {
            onePaymentForm.setFieldValue("payment_method", defaultMethodCode || undefined);
        }

        const currentMulti = multiPaymentForm.getFieldsValue();
        const nextMulti: Record<string, number> = {};
        availableMethods.forEach((m) => {
            nextMulti[m.code] = Number(currentMulti[m.code] ?? 0);
        });
        multiPaymentForm.setFieldsValue(nextMulti);
    }, [open, availableMethods, defaultMethodCode, onePaymentForm, multiPaymentForm]);

    const confirmCart = async (tenders: PaymentTenders, print: boolean) => {
        if (!onConfirm) return;
        start();
        try {
            const done = await onConfirm(tenders, print);
            if (done) {
                onePaymentForm.resetFields();
                multiPaymentForm.resetFields();
                onCancel();
            }
        } finally {
            finish();
        }
    };

    // Cart mode opens with the default method preselected for the exact amount, ready for Enter.
    const handleAfterOpenChange = (visible: boolean) => {
        if (!visible) return;
        if (isCart) {
            setPaymentMethod("one_payment");
            onePaymentForm.setFieldsValue({
                payment_method: defaultMethodCode || undefined,
                paid: due,
            });
            setRemaining(0);
            setTimeout(() => {
                paidInputRef.current?.focus();
                paidInputRef.current?.select();
            }, 0);
        }
    };

    const handlePayLater = () => {
        Modal.confirm({
            title: "تأكيد الإغلاق والدفع لاحقاً",
            content: "هل أنت متأكد من إغلاق الطلب دون دفع أي مبلغ وتسجيله كآجل؟",
            okText: "تأكيد",
            cancelText: "إلغاء",
            onOk: () => {
                if (isCart) {
                    return confirmCart({}, printReceipt);
                }
                start();
                router.post(
                    `/orders/complete-order/${order!.id}`,
                    {
                        print: false,
                    },
                    {
                        onSuccess: () => {
                            // The server already redirected to the orders screen on this type's tab.
                            message.success("تم إنهاء الطلب بنجاح");
                            onCancel();
                        },
                        onFinish: () => {
                            finish();
                        },
                        onError: (errors: any) => {
                            const msg = errors?.error || "حدث خطأ أثناء إنهاء الطلب";
                            message.error(msg);
                        },
                    }
                );
            },
        });
    };

    const onFinish = (values: any) => {
        if (availableMethods.length === 0) {
            message.error("لا توجد طرق دفع متاحة لهذا النوع من الطلبات");
            return;
        }

        const multiSum = availableMethods.reduce(
            (sum, method) => sum + Number(values[method.code] || 0),
            0
        );

        if (mode === "complete") {
            if (!allowPartial) {
                if (paymentMethod === "one_payment") {
                    if (Number(values.paid) < due) {
                        message.error("يجب أن يكون المبلغ المدفوع مساويًا للإجمالي");
                        return;
                    }
                } else {
                    if (isCart ? multiSum < due : multiSum !== due) {
                        message.error("يجب أن يكون مجموع المبالغ المدفوعة مساويًا للإجمالي");
                        return;
                    }
                }
            } else {
                if (paymentMethod === "one_payment") {
                    if (Number(values.paid || 0) <= 0 && !allowPayLater) {
                        message.error("يجب إدخال المبلغ المدفوع");
                        return;
                    }
                } else {
                    if (multiSum > due) {
                        message.error("مجموع المبالغ المدفوعة يتجاوز الإجمالي");
                        return;
                    }
                    if (multiSum <= 0 && !allowPayLater) {
                        message.error("يجب إدخال المبلغ المدفوع");
                        return;
                    }
                }
            }
        } else if (paymentMethod === "multi_payment") {
            if (multiSum > due) {
                message.error("مجموع المبالغ المدفوعة يتجاوز المتبقي");
                return;
            }
        }

        const tenders: PaymentTenders = {};
        if (paymentMethod === "one_payment") {
            const selectedCode = (values.payment_method as string | undefined) || defaultMethodCode;
            if (!selectedCode || !availableMethods.some((m) => m.code === selectedCode)) {
                message.error("طريقة الدفع المحددة غير متاحة لهذا النوع من الطلبات");
                return;
            }
            availableMethods.forEach((method) => {
                tenders[method.code] = 0;
            });
            tenders[selectedCode] = Number(values.paid || 0);
        } else {
            availableMethods.forEach((method) => {
                tenders[method.code] = Number(values[method.code] || 0);
            });
        }

        if (isCart) {
            confirmCart(tenders, printReceipt);
            return;
        }
        start();
        const print = mode === "collect" && printCollection;
        const finalValues = { ...tenders, print };

        const url = mode === "collect"
            ? route("orders.collectRemaining", order!.id)
            : `/orders/complete-order/${order!.id}`;

        router.post(url, finalValues, {
            onSuccess: () => {
                message.success(mode === "collect" ? "تم تحصيل المتبقي بنجاح" : "تم إنهاء الطلب بنجاح");
                // On complete the server already redirected to the orders screen on this type's tab.
                onCancel();
            },
            onFinish: () => {
                finish();
            },
            onError: (errors: Record<string, string>) => {
                const firstError = Object.values(errors ?? {})[0];
                message.error(firstError || "حدث خطأ أثناء إنهاء الطلب");
            },
        });
    };

    const fullPay = () => {
        onePaymentForm.setFieldsValue({
            paid: due,
        });
        setRemaining(0);
    };

    const handleCancel = () => {
        onePaymentForm.resetFields();
        multiPaymentForm.resetFields();
        onCancel();
    };

    const paymentItems = mode === "collect"
        ? [
            {
                key: "total",
                label: "الإجمالي",
                children: formatCurrency(Number(order?.total ?? 0)),
            },
            {
                key: "paid",
                label: "المدفوع",
                children: formatCurrency(paidAmount),
            },
            {
                key: "remaining",
                label: "المتبقي",
                children: formatCurrency(remainingAmount),
            },
        ]
        : isCart
        ? [
            { key: "1", label: "المجموع", children: formatCurrency(totals.subTotal) },
            ...(taxRulesEnabled && totals.tax > 0
                ? [{ key: "2", label: "الضريبة", children: formatCurrency(totals.tax) }]
                : []),
            { key: "4", label: "الخصم", children: formatCurrency(Number(totals.discount)) },
            { key: "5", label: "الاجمالي", children: formatCurrency(totals.total) },
        ]
        : [
            {
                key: "1",
                label: "المجموع",
                children: formatCurrency(totals.subTotal),
            },
            ...(taxRulesEnabled && totals.tax > 0
                ? [
                      {
                          key: "2",
                          label: "الضريبة",
                          children: formatCurrency(totals.tax),
                      },
                  ]
                : []),
            {
                key: "3",
                label: "الخدمة",
                children: formatCurrency(totals.service),
            },
            {
                key: "4",
                label: "الخصم",
                children: formatCurrency(Number(totals.discount)),
            },
            ...(totals.fees > 0
                ? [{ key: "fees", label: "رسوم إضافية", children: formatCurrency(totals.fees) }]
                : []),
            {
                key: "5",
                label: "الاجمالي",
                children: formatCurrency(totals.total),
            },
            ...(guestDue === undefined ? [] : [{ key: "guestDue", label: "المطلوب من العميل", children: formatCurrency(guestDue) }]),
        ];


    return (
        <Modal
            title="الحساب"
            open={open}
            onCancel={handleCancel}
            footer={null}
            width={800}
            destroyOnClose
            afterOpenChange={handleAfterOpenChange}
        >
            <div className="grid grid-cols-2 gap-4">
                <Descriptions bordered column={1} items={paymentItems} />
                <div>
                    {mode === "complete" && allowPartial && (
                        <div className="mb-4 p-2.5 bg-blue-50 border border-blue-200 rounded text-blue-800 text-sm">
                            مسموح بالدفع الجزئي لهذا النوع من الطلبات.
                        </div>
                    )}

                    {availableMethods.length === 0 && (
                        <Alert
                            type="warning"
                            showIcon
                            className="mb-4"
                            message="لا توجد طرق دفع متاحة لهذا النوع من الطلبات"
                        />
                    )}

                    <Radio.Group
                        onChange={(e) => setPaymentMethod(e.target.value)}
                        value={paymentMethod}
                        className="mb-4"
                    >
                        <Radio value="one_payment">الدفع بطريقة واحدة</Radio>
                        <Radio value="multi_payment">
                            الدفع باكثر من طريقة
                        </Radio>
                    </Radio.Group>

                    {paymentMethod === "one_payment" && (
                        <Form
                            form={onePaymentForm}
                            onFinish={onFinish}
                            initialValues={{
                                payment_method: defaultMethodCode || undefined,
                                paid: 0,
                            }}
                            layout="vertical"
                        >
                            <Form.Item
                                name="paid"
                                label="المبلغ المدفوع"
                                rules={[
                                    {
                                        required: true,
                                        message: "المبلغ المدفوع مطلوب",
                                    },
                                ]}
                            >
                                <InputNumber
                                    ref={paidInputRef}
                                    className="w-full"
                                    min={0}
                                    onChange={(value) =>
                                        setRemaining(
                                            due - (value || 0)
                                        )
                                    }
                                />
                            </Form.Item>
                            <Form.Item>
                                <Button onClick={fullPay}>المبلغ كامل</Button>
                            </Form.Item>
                            <Typography.Text className="block mb-4">
                                {isCart && remaining < 0
                                    ? <>الباقي للعميل : {formatCurrency(-remaining)}</>
                                    : <>المبلغ المتبقي : {formatCurrency(remaining)}</>}
                            </Typography.Text>
                            <Form.Item
                                name="payment_method"
                                rules={[
                                    {
                                        required: true,
                                        message: "اختر طريقة الدفع",
                                    },
                                ]}
                            >
                                <Radio.Group>
                                    {availableMethods.map((method) => (
                                        <Radio key={method.code} value={method.code}>
                                            {method.label}
                                        </Radio>
                                    ))}
                                </Radio.Group>
                            </Form.Item>
                            <Form.Item>
                                <div className="flex items-center gap-2">
                                    <Button
                                        loading={loading}
                                        disabled={loading || availableMethods.length === 0}
                                        htmlType="submit"
                                        type="primary"
                                    >
                                        تم
                                    </Button>
                                    {mode === "collect" && (
                                        <Checkbox
                                            checked={printCollection}
                                            onChange={(e) => setPrintCollection(e.target.checked)}
                                        >
                                            طباعة إيصال التحصيل
                                        </Checkbox>
                                    )}
                                    {isCart && (
                                        <Checkbox
                                            checked={printReceipt}
                                            onChange={(e) => setPrintReceipt(e.target.checked)}
                                        >
                                            طباعة الفاتورة
                                        </Checkbox>
                                    )}
                                    {mode === "complete" && allowPayLater && (
                                        <Button
                                            danger
                                            onClick={handlePayLater}
                                            loading={loading}
                                            disabled={loading}
                                        >
                                            إغلاق والدفع لاحقاً
                                        </Button>
                                    )}
                                </div>
                            </Form.Item>
                        </Form>
                    )}

                    {paymentMethod === "multi_payment" && (
                        <Form
                            form={multiPaymentForm}
                            onFinish={onFinish}
                            layout="vertical"
                        >
                            {availableMethods.map((method) => (
                                <Form.Item
                                    key={method.code}
                                    name={method.code}
                                    initialValue={0}
                                    label={`المبلغ المدفوع ${method.label}`}
                                >
                                    <InputNumber className="w-full" min={0} />
                                </Form.Item>
                            ))}
                            <Form.Item>
                                <div className="flex items-center gap-2">
                                    <Button
                                        loading={loading}
                                        disabled={loading || availableMethods.length === 0}
                                        htmlType="submit"
                                        type="primary"
                                    >
                                        تم
                                    </Button>
                                    {mode === "collect" && (
                                        <Checkbox
                                            checked={printCollection}
                                            onChange={(e) => setPrintCollection(e.target.checked)}
                                        >
                                            طباعة إيصال التحصيل
                                        </Checkbox>
                                    )}
                                    {isCart && (
                                        <Checkbox
                                            checked={printReceipt}
                                            onChange={(e) => setPrintReceipt(e.target.checked)}
                                        >
                                            طباعة الفاتورة
                                        </Checkbox>
                                    )}
                                    {mode === "complete" && allowPayLater && (
                                        <Button
                                            danger
                                            onClick={handlePayLater}
                                            loading={loading}
                                            disabled={loading}
                                        >
                                            إغلاق والدفع لاحقاً
                                        </Button>
                                    )}
                                </div>
                            </Form.Item>
                        </Form>
                    )}
                </div>
            </div>
        </Modal>
    );
}
