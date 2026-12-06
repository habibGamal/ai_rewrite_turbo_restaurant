import React, { useEffect, useState } from 'react';
import { Head, usePage, router } from '@inertiajs/react';
import { Button, Descriptions, Empty, Form, Input, InputNumber, Modal, Popconfirm, Switch, Tabs, notification } from 'antd';
import { CheckCircleOutlined, LockOutlined } from '@ant-design/icons';
import CashierLayout from '@/Layouts/CashierLayout';
import { OrderTypeTab } from '@/Components/Orders/Index/OrderTypeTab';
import { DisplayTab } from '@/Components/Orders/Index/DisplayTab';
import { ShiftExpensesTab } from '@/Components/Orders/Index/ShiftExpensesTab';
import { ReceivablesTab } from '@/Components/Orders/Index/ReceivablesTab';
import { orderTypeIcon } from '@/helpers/orderTypeIcon';
import type { CashierTab, Order, Receivable, User } from '@/types';
import { useModule } from '@/hooks/useModule';
import { useTerms } from '@/lib/wording';
import BadgeScanForm from '@/Components/Auth/BadgeScanForm';
import { CaptainGateProvider, useCaptainGate } from '@/Components/Captain/CaptainGate';
import { useCaptainMode } from '@/hooks/useCaptainMode';

/** How often the locked captain screen asks for fresh orders (it has no live channel). */
const LOCKED_POLL_MS = 10_000;

const LOCK_MESSAGES: Record<string, string> = {
    no_shift: 'لا توجد وردية مفتوحة',
    no_terminal: 'هذا الجهاز غير مربوط بمنفذ بيع',
    terminal_closed: 'منفذ البيع مغلق',
};

interface IndexProps {
    orders: Order[];
    tabs: CashierTab[];
    receivables: Receivable[];
    currentShift: { id: number } | null;
    captainLock?: { state: string } | null;
    defaultTab?: string | null;
    kdsCashierStatusEnabled?: boolean;
    lockedTerminalId?: number | null;
    auth: {
        user: User | null;
    };
    tabsOrientation?: 'horizontal' | 'vertical';
}

interface TerminalInfo {
    id: number;
    name: string;
    sessionId: number | null;
    cashier: string | null;
    openedAt: string | null;
}

const OrdersIndexContent: React.FC<IndexProps> = ({
    orders,
    tabs,
    receivables,
    currentShift,
    defaultTab,
    kdsCashierStatusEnabled = true,
    auth,
    tabsOrientation,
    captainLock,
}) => {
    const captain = useCaptainMode();
    const gate = useCaptainGate();
    const locked = gate.locked;
    // A captain's login is for one order: while it is on this screen (a
    // follow-up modal such as «عدد الأفراد»), no shift or drawer buttons.
    const captainOnScreen = captain?.sessionKind === 'captain';
    const lockState = captainLock?.state ?? 'ready';
    const pageProps = usePage().props as {
        tabsOrientation?: 'horizontal' | 'vertical';
        terminal?: TerminalInfo | null;
        lockedTerminalId?: number | null;
    };
    const terminal = pageProps.terminal ?? null;
    const lockedTerminalId = pageProps.lockedTerminalId ?? null;
    const [deviceOnly, setDeviceOnly] = useState(false);
    const [closeDrawerOpen, setCloseDrawerOpen] = useState(false);
    const [switchOpen, setSwitchOpen] = useState(false);
    const visibleOrders =
        lockedTerminalId !== null
            ? orders.filter((order) => order.terminal_id === lockedTerminalId)
            : terminal && deviceOnly
              ? orders.filter((order) => order.terminal_id === terminal.id)
              : orders;
    const effectiveOrientation = tabsOrientation ?? pageProps.tabsOrientation ?? 'horizontal';
    const isVertical = effectiveOrientation === 'vertical';
    const { user } = auth;
    const restaurantEnabled = useModule('restaurant');
    const terms = useTerms();
    const hasFloor = tabs.some((item) => item.presentation?.body === 'floor');
    // Locked captain screen: no user means no private channel, so poll with partial reloads.
    useEffect(() => {
        if (!locked) {
            return;
        }

        const timer = window.setInterval(() => {
            if (document.visibilityState === 'visible') {
                router.reload({ only: ['orders', 'tabs', 'captainLock', 'currentShift'] });
            }
        }, LOCKED_POLL_MS);

        return () => window.clearInterval(timer);
    }, [locked]);

    useEffect(() => {
        if (locked || !currentShift || !window.Echo) {
            return;
        }

        const channel = window.Echo.private(`shift.${currentShift.id}`);
        const refresh = () => router.reload({ only: ['orders', 'tabs'] });
        const events = [
            'order.created',
            'order.completed',
            'order.cancelled',
            'order.type_changed',
        ];
        events.forEach((event) => channel.listen(`.${event}`, refresh));

        const handleKitchenUpdate = (data: { ticket_id: number; order_number: number; reason: string }) => {
            router.reload({
                only: ['orders'],
            });
            if (data.reason === 'done' && kdsCashierStatusEnabled && restaurantEnabled) {
                const audio = new Audio('/audio/web-notification.wav');
                audio.play().catch(() => {});
                notification.success({
                    message: `طلب رقم ${data.order_number} جاهز`,
                    description: terms.kitchenItemsReady,
                    icon: <CheckCircleOutlined style={{ color: '#52c41a' }} />,
                    placement: 'topLeft',
                });
            }
        };

        channel.listen('.KitchenTicketUpdated', handleKitchenUpdate);

        return () => {
            events.forEach((event) => channel.stopListening(`.${event}`, refresh));
            channel.stopListening('.KitchenTicketUpdated', handleKitchenUpdate);
        };
    }, [currentShift?.id, locked, hasFloor, kdsCashierStatusEnabled, restaurantEnabled]);
    const renderedTabs = tabs;

    const initialTab = () => {
        const hash =
            window.location.hash.replace('#', '') ||
            new URLSearchParams(window.location.search).get('tab') ||
            defaultTab ||
            '';
        const found = renderedTabs.find(
            (candidate) =>
                candidate.key === hash ||
                candidate.code === hash ||
                candidate.key === `type:${hash}` ||
                candidate.key === `system:${hash}`
        );
        return found?.key ?? renderedTabs[0]?.key ?? '';
    };

    const [tab, setTab] = useState(initialTab);
    const [endShiftModalVisible, setEndShiftModalVisible] = useState(false);
    const [form] = Form.useForm();

    const endShift = (values: any) => {
        router.post(route('shifts.end'), { ...values });
        setEndShiftModalVisible(false);
    };

    const endShiftWithZero = () => {
        router.post(route('shifts.end'), { real_end_cash: 0 });
    };

    const closeDrawer = (values: { note?: string }) => {
        router.post(route('terminals.close'), values);
        setCloseDrawerOpen(false);
    };

    const tabLabel = (tab: CashierTab) => (
        <span className="inline-flex items-center gap-2">
            {orderTypeIcon(tab.icon)}
            <span>{tab.label}</span>
            {tab.forcedVisible && (
                <span className="text-xs text-gray-400">مخفي</span>
            )}
        </span>
    );

    const activeTabKey = tab;
    const tabItems = renderedTabs.map((tab) => {
        if (tab.kind === 'type') {
            return {
                label: tabLabel(tab),
                children: (
                    <OrderTypeTab
                        tab={tab}
                        orders={visibleOrders}
                        shiftId={currentShift?.id}
                        active={activeTabKey === tab.key}
                    />
                ),
                key: tab.key,
            };
        }

        const children =
            tab.key === 'system:receivables' ? (
                <ReceivablesTab orders={receivables} />
            ) : tab.key === 'system:expenses' ? (
                <ShiftExpensesTab />
            ) : tab.key === 'system:cancelled' ? (
                <DisplayTab
                    orders={visibleOrders.filter((order) => order.status === 'cancelled')}
                />
            ) : (
                <DisplayTab
                    orders={visibleOrders.filter((order) => order.status === 'completed')}
                />
            );

        return {
            label: tabLabel(tab),
            children,
            key: tab.key,
        };
    });

    // «جعل هذا الجهاز جهاز كابتن»: only for a user holding the permission, signed in with e-mail.
    const captainDeviceButton =
        captain?.canMarkDevice && !locked ? (
            captain.station ? (
                <Popconfirm
                    title="لن يعود هذا الجهاز جهاز كابتن. متابعة؟"
                    okText="نعم"
                    cancelText="لا"
                    onConfirm={() => router.delete(route('captain.device.unmark'))}
                >
                    <Button data-testid="captain-unmark-device">إلغاء جهاز الكابتن</Button>
                </Popconfirm>
            ) : (
                <Popconfirm
                    title="ستعرض شاشة الكاشير على هذا الجهاز مقفلة وتطلب البادج قبل كل إجراء. متابعة؟"
                    okText="نعم"
                    cancelText="لا"
                    onConfirm={() => router.post(route('captain.device.mark'))}
                >
                    <Button data-testid="captain-mark-device">جعل هذا الجهاز جهاز كابتن</Button>
                </Popconfirm>
            )
        ) : null;

    return (
        <CashierLayout>
            <Head title="إدارة الطلبات" />

            <div className="p-4">
                <div className="flex justify-between">
                    {locked ? (
                        <div className="flex items-center gap-2 text-gray-500" data-testid="captain-locked">
                            <LockOutlined />
                            <span>الشاشة مقفلة، اضغط على أي إجراء وامسح البادج للمتابعة</span>
                        </div>
                    ) : (
                        <Descriptions data-testid="user-info">
                            <Descriptions.Item label="الموظف">{user?.email}</Descriptions.Item>
                        </Descriptions>
                    )}

                    {locked ? (
                        <div className="flex items-center gap-2">
                            <Button type="primary" onClick={() => gate.openFullLogin()} data-testid="captain-full-login">
                                دخول
                            </Button>
                        </div>
                    ) : captainOnScreen ? (
                        <div data-testid="captain-on-screen" />
                    ) : terminal ? (
                        <div className="flex items-center gap-4" data-testid="drawer-bar">
                            <span className="whitespace-nowrap">
                                <strong>{terminal.name}</strong>
                                {terminal.cashier ? ` · ${terminal.cashier}` : ''}
                                {terminal.openedAt
                                    ? ` · من ${new Date(terminal.openedAt).toLocaleTimeString('ar-EG')}`
                                    : ''}
                            </span>
                            {lockedTerminalId === null && (
                                <span className="inline-flex items-center gap-2 whitespace-nowrap">
                                    <Switch size="small" checked={deviceOnly} onChange={setDeviceOnly} />
                                    طلبات هذا الجهاز
                                </span>
                            )}
                            {captainDeviceButton}
                            <Button onClick={() => setSwitchOpen(true)}>تبديل الكاشير</Button>
                            <Button onClick={() => setCloseDrawerOpen(true)}>إغلاق منفذ البيع</Button>
                        </div>
                    ) : (
                        <div className="flex items-center gap-2">
                            {captainDeviceButton}
                            <Button onClick={() => setSwitchOpen(true)}>تبديل الكاشير</Button>
                            <Popconfirm
                                title="هل انت متأكد؟"
                                onConfirm={() => endShiftWithZero()}
                                okText="نعم"
                                cancelText="لا"
                            >
                                <Button>انهاء الشيفت</Button>
                            </Popconfirm>
                        </div>
                    )}

                    <Modal
                        open={switchOpen}
                        onCancel={() => setSwitchOpen(false)}
                        title="تبديل الكاشير بالبادج"
                        footer={null}
                        destroyOnHidden
                    >
                        <BadgeScanForm
                            action={route('badge.switch')}
                            submitLabel="دخول"
                            onDone={() => setSwitchOpen(false)}
                        />
                    </Modal>

                    <Modal
                        open={closeDrawerOpen}
                        onCancel={() => setCloseDrawerOpen(false)}
                        title={terminal ? `إغلاق «${terminal.name}»` : ''}
                        footer={null}
                        destroyOnHidden
                    >
                        <Form onFinish={closeDrawer} layout="vertical">
                            <Form.Item name="note" label="ملاحظة (اختياري)">
                                <Input.TextArea rows={2} maxLength={1000} />
                            </Form.Item>
                            <Button htmlType="submit" type="primary" danger>
                                إغلاق منفذ البيع
                            </Button>
                        </Form>
                    </Modal>

                    <Modal
                        open={endShiftModalVisible}
                        onCancel={() => setEndShiftModalVisible(false)}
                        title="انهاء الشيفت"
                        footer={null}
                    >
                        <Form onFinish={endShift} layout="vertical" form={form}>
                            <Form.Item
                                name="real_end_cash"
                                label="النقدية الفعلية"
                                rules={[
                                    {
                                        required: true,
                                        message: 'النقدية الفعلية مطلوبة',
                                    },
                                ]}
                            >
                                <InputNumber min={0} className="w-full" />
                            </Form.Item>
                            <Form.Item>
                                <Button htmlType="submit" type="primary">
                                    تم
                                </Button>
                            </Form.Item>
                        </Form>
                    </Modal>
                </div>

                {locked && lockState !== 'ready' ? (
                    <Empty
                        data-testid="captain-lock-state"
                        image={Empty.PRESENTED_IMAGE_SIMPLE}
                        description={LOCK_MESSAGES[lockState] ?? 'الشاشة غير متاحة حالياً'}
                        className="py-16"
                    >
                        <Button type="primary" onClick={() => gate.openFullLogin()}>
                            دخول
                        </Button>
                    </Empty>
                ) : tabItems.length === 0 ? (
                    <Empty
                        data-testid="no-tabs"
                        description="لا توجد تبويبات متاحة لك"
                        className="py-16"
                    />
                ) : (
                    <Tabs
                        className={isVertical ? 'cashier-vertical-tabs' : undefined}
                        tabPosition={isVertical ? 'right' : 'top'}
                        onChange={(key) => {
                            setTab(key);
                            // replaceState, not location.hash: a hash change fires popstate,
                            // and the layout reloads the whole page on popstate.
                            window.history.replaceState(window.history.state, '', `${window.location.pathname}#${key}`);
                        }}
                        activeKey={tab}
                        type="card"
                        size="large"
                        items={tabItems}
                    />
                )}
            </div>
        </CashierLayout>
    );
};

const OrdersIndex: React.FC<IndexProps> = (props) => (
    <CaptainGateProvider>
        <OrdersIndexContent {...props} />
    </CaptainGateProvider>
);

export default OrdersIndex;
