import React, { useState } from "react";
import { router } from "@inertiajs/react";
import { Button, Col, Empty, Row, Typography, message } from "antd";
import {
    PlusOutlined,
    PhoneOutlined,
    CarOutlined,
} from "@ant-design/icons";
import { orderStatus } from "@/helpers/orderState";
import useModal from "@/hooks/useModal";
import ChooseTableForm from "@/Components/Orders/ChooseTableForm";
import GuestsCountModal from "@/Components/Orders/GuestsCountModal";
import { endCaptainSession, useCaptainMode } from "@/hooks/useCaptainMode";
import {
    formatTableLabel,
    resolveTableLabel,
} from "@/Components/Floor/floorLayout";
import { OrderCard } from "./OrderCard";
import { OrderTimer } from "./OrderTimer";
import { InstantSaleTab } from "./InstantSaleTab";
import type { CashierTab, Order, OrderDisplay } from "@/types";
import IfModule from "@/Components/IfModule";
import { useTerms } from "@/lib/wording";
import { useCaptainGate } from "@/Components/Captain/CaptainGate";

const webOrderStatus = (status: string) => {
    const statusConfig: Record<string, { color: string; text: string }> = {
        pending: { color: "orange", text: "في الإنتظار" },
        processing: { color: "blue", text: "قيد التشغيل" },
        out_for_delivery: { color: "purple", text: "في طريق التوصيل" },
        completed: { color: "green", text: "مكتمل" },
        cancelled: { color: "red", text: "ملغي" },
    };

    return statusConfig[status] || { color: "gray", text: status };
};

interface OrderTypeTabProps {
    tab: CashierTab;
    orders: Order[];
    shiftId?: number;
    active?: boolean;
}

export const OrderTypeTab: React.FC<OrderTypeTabProps> = ({ tab, orders, shiftId, active }) => {
    const gate = useCaptainGate();

    if (tab.presentation?.body === "instant") {
        // Locked captain screen: the sale screen opens after the badge.
        if (gate.locked) {
            return (
                <div className="mt-8 flex flex-col items-center gap-4">
                    <Empty
                        image={Empty.PRESENTED_IMAGE_SIMPLE}
                        description="سجّل دخولك لبدء بيع مباشر"
                    />
                    <Button type="primary" size="large" onClick={() => gate.unlock()}>
                        بدء بيع مباشر
                    </Button>
                </div>
            );
        }
        if (!tab.instant) {
            return (
                <Empty
                    className="mt-8"
                    image={Empty.PRESENTED_IMAGE_SIMPLE}
                    description="البيع المباشر غير متاح"
                />
            );
        }
        return <InstantSaleTab tab={tab} shiftId={shiftId} active={active} />;
    }

    return <OrderTypeTabBody tab={tab} orders={orders} />;
};

const OrderTypeTabBody: React.FC<OrderTypeTabProps> = ({ tab, orders }) => {
    const baseTableModal = useModal();
    const terms = useTerms();
    const { guard } = useCaptainGate();
    // A captain who backs out of a follow-up step (table, guests) is logged out at once.
    const captainSession = useCaptainMode()?.sessionKind ?? null;
    const leaveIfCaptain = () => {
        if (captainSession === "captain") endCaptainSession();
    };
    const tableModal = {
        ...baseTableModal,
        onCancel: () => {
            baseTableModal.onCancel();
            leaveIfCaptain();
        },
    };

    const presentation = tab.presentation!;
    const creation = presentation.creation;
    const guestsMode = tab.guests_mode ?? "off";
    const [pendingOpen, setPendingOpen] = useState<Record<string, string> | null>(null);

    // Types that record guests ask «عدد الأفراد» before the order is opened.
    const openOrder = (payload: Record<string, string>) => {
        if (guestsMode === "off") {
            router.post(route("orders.store"), payload);
            return;
        }
        setPendingOpen(payload);
    };

    const submitGuests = (guests: number | null) => {
        if (!pendingOpen) return;
        router.post(route("orders.store"), {
            ...pendingOpen,
            ...(guests ? { guests_count: guests } : {}),
        });
        setPendingOpen(null);
    };

    const guestsModal = (
        <GuestsCountModal
            open={pendingOpen !== null}
            mode={guestsMode}
            okText="فتح الطلب"
            onCancel={() => {
                setPendingOpen(null);
                leaveIfCaptain();
            }}
            onSubmit={submitGuests}
        />
    );

    const tabOrders = orders.filter(
        (order) =>
            order.type === tab.code &&
            presentation.statuses.includes(order.status)
    );

    const sortedOrders =
        creation === "none"
            ? [...tabOrders].sort((a, b) =>
                  a.order_number > b.order_number ? -1 : 1
              )
            : [...tabOrders].sort((a, b) => {
                  if (a.status === b.status) {
                      return 0;
                  }
                  return a.status > b.status ? -1 : 1;
              });

    const makeNewOrder = (values: any) => {
        const tableNumber = `${values.tableType} - ${values.tableNumber}`;
        if (
            presentation.body === "floor" &&
            tab.layout?.tables.some((table) => table.number === tableNumber)
        ) {
            message.error(terms.tableAlreadyInLayout);
            return;
        }
        tableModal.closeModal();
        openOrder({
            type: tab.code!,
            table_number: tableNumber,
        });
    };

    const createOrder = () => {
        guard(() => openOrder({ type: tab.code! }));
    };

    const cardDetails = (display: OrderDisplay | undefined, order: Order) => {
        if (!display?.showCustomer && !display?.showDriver) {
            return null;
        }

        const phone = order.customer?.phone || "غير معروف";

        return (
            <div className="space-y-1 text-sm">
                {display.showCustomer &&
                    display.showDriver &&
                    order.customer?.name && (
                        <Typography.Text className="block">
                            اسم العميل: {order.customer.name}
                        </Typography.Text>
                    )}
                {display.showCustomer && (
                    <Typography.Text className="flex items-center gap-2">
                        <PhoneOutlined style={{ color: "#d7a600" }} />
                        {display.showDriver ? (
                            phone
                        ) : (
                            <>رقم العميل {phone}</>
                        )}
                    </Typography.Text>
                )}
                {display.showDriver && (
                    <Typography.Text className="flex items-center gap-2">
                        <CarOutlined style={{ color: "#1890ff" }} />
                        السائق: {order.driver?.name || "غير معروف"}
                    </Typography.Text>
                )}
            </div>
        );
    };

    if (presentation.body === "floor" && tab.layout) {
        const layout = tab.layout;
        const labelConfig = resolveTableLabel(layout.tableLabel);
        const layoutTableNumbers = new Set(
            layout.tables.map((table) => String(table.number))
        );
        const outsideOccupied = Object.entries(tab.occupancy ?? {}).filter(
            ([tableNumber]) => !layoutTableNumbers.has(String(tableNumber))
        );

        return (
            <div className="space-y-3" dir="rtl">
                {guestsModal}
                <IfModule name="restaurant">
                    <ChooseTableForm tableModal={tableModal} onFinish={makeNewOrder} />
                </IfModule>

                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div className="flex items-center gap-5 bg-white border border-slate-200 rounded-lg px-4 h-10 text-sm font-medium text-slate-700">
                        <span className="inline-flex items-center gap-1.5">
                            <span
                                className="w-3.5 h-3.5 rounded-xs inline-block"
                                style={{
                                    backgroundColor: "#ffffff",
                                    border: "1px solid #cbd5e1",
                                }}
                            />
                            <span>متاحة</span>
                        </span>
                        <span className="inline-flex items-center gap-1.5">
                            <span
                                className="w-3.5 h-3.5 rounded-xs inline-block"
                                style={{
                                    backgroundColor: "#ea580c",
                                    border: "1px solid #c2410c",
                                }}
                            />
                            <span>مشغولة</span>
                        </span>
                        <span className="inline-flex items-center gap-1.5">
                            <span
                                className="w-3.5 h-3.5 rounded-xs inline-block"
                                style={{
                                    backgroundColor: "#e2e8f0",
                                    border: "1px dashed #94a3b8",
                                }}
                            />
                            <span>غير نشطة</span>
                        </span>
                    </div>

                    <Button
                        icon={<PlusOutlined />}
                        onClick={() => guard(() => tableModal.showModal())}
                        className="h-10 px-4 font-medium"
                    >
                        {terms.tableOutsideLayout}
                    </Button>
                </div>

                <div
                    dir="rtl"
                    style={{
                        display: "grid",
                        gridTemplateColumns: `repeat(${layout.columns}, minmax(96px, 1fr))`,
                        gridTemplateRows: `repeat(${layout.rows}, 96px)`,
                        gap: 6,
                        paddingTop: 10,
                        overflowX: "auto",
                    }}
                >
                    {layout.sections.map((section, index) => (
                        <div
                            key={`section-bg-${index}`}
                            style={{
                                gridColumn: `${section.col + 1} / span ${section.colSpan}`,
                                gridRow: `${section.row + 1} / span ${section.rowSpan}`,
                                background: section.color,
                                borderRadius: 10,
                                border: "1px solid rgba(0, 0, 0, 0.08)",
                                zIndex: 0,
                            }}
                        />
                    ))}
                    {layout.tables.map((table) => {
                        const occupied = tab.occupancy?.[table.number];
                        const isRound = table.shape === "round";
                        const isInactive = !table.active && !occupied;

                        const bgColor = occupied
                            ? "#ea580c"
                            : table.active
                              ? "#ffffff"
                              : "#e2e8f0";
                        const borderColor = occupied
                            ? "#c2410c"
                            : table.active
                              ? "#cbd5e1"
                              : "#94a3b8";
                        const textColor = occupied
                            ? "#ffffff"
                            : table.active
                              ? "#1e293b"
                              : "#64748b";

                        return (
                            <Button
                                key={table.number}
                                disabled={isInactive}
                                onClick={() =>
                                    guard(() =>
                                        occupied
                                            ? router.visit(`/orders/manage/${occupied.id}`)
                                            : openOrder({
                                                  type: tab.code!,
                                                  table_number: String(table.number),
                                              })
                                    )
                                }
                                style={{
                                    height: "100%",
                                    width: "100%",
                                    zIndex: 1,
                                    gridColumn: `${table.col + 1} / span ${table.colSpan}`,
                                    gridRow: `${table.row + 1} / span ${table.rowSpan}`,
                                    borderRadius: isRound ? "9999px" : 12,
                                    backgroundColor: bgColor,
                                    borderColor,
                                    borderStyle: isInactive ? "dashed" : "solid",
                                    color: textColor,
                                    opacity: isInactive ? 0.65 : 1,
                                }}
                            >
                                <span
                                    className="flex flex-col items-center justify-center leading-tight"
                                    style={{ color: textColor }}
                                >
                                    <span className="font-bold">
                                        {formatTableLabel(table, layout.tableLabel)}
                                    </span>
                                    {occupied ? (
                                        (labelConfig.showOrderNumber ||
                                            labelConfig.showTimer) && (
                                            <span
                                                className="text-xs mt-1 font-medium flex flex-col items-center"
                                                style={{ color: "#ffffff" }}
                                            >
                                                {labelConfig.showOrderNumber && (
                                                    <span>
                                                        طلب #{occupied.order_number}
                                                    </span>
                                                )}
                                                {labelConfig.showTimer && (
                                                    <OrderTimer
                                                        createdAt={occupied.created_at}
                                                    />
                                                )}
                                            </span>
                                        )
                                    ) : (
                                        <span
                                            className="text-xs mt-1"
                                            style={{
                                                color: table.active
                                                    ? "#047857"
                                                    : "#64748b",
                                            }}
                                        >
                                            {table.active ? "متاحة" : "غير نشطة"}
                                        </span>
                                    )}
                                </span>
                            </Button>
                        );
                    })}
                    {layout.sections.map((section, index) => (
                        <div
                            key={`section-label-${index}`}
                            style={{
                                gridColumn: `${section.col + 1} / span ${section.colSpan}`,
                                gridRow: `${section.row + 1} / span ${section.rowSpan}`,
                                zIndex: 2,
                                pointerEvents: "none",
                                alignSelf: "start",
                                justifySelf: "start",
                                marginTop: -9,
                                marginRight: 8,
                            }}
                        >
                            <span
                                style={{
                                    display: "inline-block",
                                    backgroundColor: "rgba(255, 255, 255, 0.94)",
                                    border: "1px solid rgba(15, 23, 42, 0.16)",
                                    boxShadow: "0 1px 2px rgba(0, 0, 0, 0.06)",
                                    borderRadius: 9999,
                                    padding: "1px 8px",
                                    fontSize: 11,
                                    fontWeight: 700,
                                    color: "#1e293b",
                                    lineHeight: 1.4,
                                }}
                            >
                                {section.name}
                            </span>
                        </div>
                    ))}
                </div>

                {outsideOccupied.length > 0 && (
                    <div className="bg-white border border-slate-200 rounded-xl p-3 space-y-2.5">
                        <div className="text-sm font-bold text-slate-700">
                            {terms.tablesOutsideLayout}
                        </div>
                        <div className="flex flex-wrap gap-2.5">
                            {outsideOccupied.map(([tableNumber, occupied]) => (
                                <Button
                                    key={tableNumber}
                                    onClick={() =>
                                        guard(() => router.visit(`/orders/manage/${occupied.id}`))
                                    }
                                    style={{
                                        minWidth: 140,
                                        height: "auto",
                                        padding: "10px 16px",
                                        borderRadius: 12,
                                        backgroundColor: "#ea580c",
                                        borderColor: "#c2410c",
                                        borderStyle: "solid",
                                        color: "#ffffff",
                                    }}
                                >
                                    <span
                                        className="flex flex-col items-center justify-center leading-tight"
                                        style={{ color: "#ffffff" }}
                                    >
                                        <span className="font-bold">
                                            {formatTableLabel(
                                                { number: tableNumber },
                                                layout.tableLabel
                                            )}
                                        </span>
                                        {(labelConfig.showOrderNumber ||
                                            labelConfig.showTimer) && (
                                            <span
                                                className="text-xs mt-1 font-medium flex flex-col items-center"
                                                style={{ color: "#ffffff" }}
                                            >
                                                {labelConfig.showOrderNumber && (
                                                    <span>
                                                        طلب #{occupied.order_number}
                                                    </span>
                                                )}
                                                {labelConfig.showTimer && (
                                                    <OrderTimer
                                                        createdAt={occupied.created_at}
                                                    />
                                                )}
                                            </span>
                                        )}
                                    </span>
                                </Button>
                            ))}
                        </div>
                    </div>
                )}
            </div>
        );
    }

    if (creation === "none" && sortedOrders.length === 0) {
        return (
            <Empty
                className="mt-8"
                image={Empty.PRESENTED_IMAGE_SIMPLE}
                description="لا يوجد طلبات"
            />
        );
    }

    return (
        <div>
            {guestsModal}
            {creation === "choose_table" && (
                <IfModule name="restaurant">
                    <ChooseTableForm
                        tableModal={tableModal}
                        onFinish={makeNewOrder}
                    />
                </IfModule>
            )}

            <Row gutter={[16, 16]}>
                {creation === "choose_table" && (
                    <Col span={6}>
                        <Button
                            onClick={() => guard(() => tableModal.showModal())}
                            className="h-36 w-full"
                            icon={<PlusOutlined style={{ fontSize: "48px" }} />}
                            type="primary"
                            size="large"
                        >
                            <div className="mt-2">{terms.addTable}</div>
                        </Button>
                    </Col>
                )}

                {creation === "immediate" && (
                    <Col span={6}>
                        <Button
                            onClick={createOrder}
                            className="h-36 w-full"
                            type="primary"
                            size="large"
                        >
                            <div
                                className="mt-2"
                                style={{
                                    fontSize: "18px",
                                    textAlign: "center",
                                    width: "100%",
                                }}
                            >
                                إنشاء طلب {tab.label}
                            </div>
                        </Button>
                    </Col>
                )}

                {sortedOrders.map((order) => (
                    <OrderCard
                        key={order.id}
                        order={order}
                        headerTitle={
                            presentation.cardTitle === "table"
                                ? `${terms.table} ${order.dine_table_number || "غير محدد"}`
                                : `# طلب رقم ${order.order_number}`
                        }
                        subtitle={
                            presentation.cardTitle === "table"
                                ? `# طلب رقم ${order.order_number}`
                                : undefined
                        }
                        statusConfig={
                            creation === "none"
                                ? webOrderStatus(order.status)
                                : orderStatus(order.status)
                        }
                        linkPrefix={
                            creation === "none"
                                ? "/web-orders/manage-web-order/"
                                : "/orders/manage/"
                        }
                        className={
                            creation === "none"
                                ? "space-y-3 hover:shadow-lg transition-shadow"
                                : "space-y-3"
                        }
                    >
                        {creation === "none" ? (
                            <Typography.Text className="flex items-center gap-2 text-amber-600">
                                <PhoneOutlined size={16} />
                                رقم العميل {order.customer?.phone || "غير معروف"}
                            </Typography.Text>
                        ) : (
                            cardDetails(order.display ?? tab.display, order)
                        )}
                    </OrderCard>
                ))}
            </Row>

            {sortedOrders.length === 0 && (
                <div className="mx-auto">
                    <Empty
                        className="mt-8"
                        image={Empty.PRESENTED_IMAGE_SIMPLE}
                        description="لا يوجد طلبات"
                    />
                </div>
            )}
        </div>
    );
};
