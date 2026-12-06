import React, { createContext, useCallback, useContext, useMemo, useRef, useState } from 'react';
import { router } from '@inertiajs/react';
import { ConfigProvider, Modal } from 'antd';
import { cashierTheme } from '@/theme/cashierTheme';
import axios from 'axios';
import BadgeScanForm from '@/Components/Auth/BadgeScanForm';
import { useCaptainMode } from '@/hooks/useCaptainMode';

interface CaptainGateValue {
    /** True while the cashier screen is locked (a captain station, nobody logged in). */
    locked: boolean;
    /**
     * Run an action. When the screen is locked, ask for the badge first and
     * run the action once the captain is logged in.
     */
    guard: (action: () => void) => void;
    /** Ask for the badge, then ask the server for the full cashier screen (partial reload). */
    unlock: () => void;
    /** The «دخول» button: full login, then the normal cashier screen. */
    openFullLogin: () => void;
}

const CaptainGateContext = createContext<CaptainGateValue>({
    locked: false,
    guard: (action) => action(),
    unlock: () => undefined,
    openFullLogin: () => undefined,
});

export const useCaptainGate = () => useContext(CaptainGateContext);

/** Props the cashier screen needs again once someone is logged in. */
const DESK_PROPS = [
    'auth',
    'captainMode',
    'orders',
    'tabs',
    'defaultTab',
    'receivables',
    'paymentMethods',
    'currentShift',
    'expenses',
    'expenseTypes',
    'lockedTerminalId',
    'captainLock',
];

const loginError = (error: any): string => {
    const errors = error?.response?.data?.errors;

    return errors?.badge?.[0] ?? error?.response?.data?.message ?? 'تعذر الدخول، حاول مرة أخرى.';
};

/**
 * Locked cashier screen of a captain station: every action opens the badge
 * modal; after a good badge the original action carries on. The login is a
 * JSON call (not an Inertia visit), because a visit to the cashier screen
 * would end a captain's session at once.
 */
export function CaptainGateProvider({ children }: { children: React.ReactNode }) {
    const captain = useCaptainMode();
    const locked = captain?.locked ?? false;
    const [mode, setMode] = useState<'captain' | 'full' | null>(null);
    const pending = useRef<(() => void) | null>(null);

    const ask = useCallback((next: 'captain' | 'full', action: (() => void) | null) => {
        pending.current = action;
        setMode(next);
    }, []);

    const guard = useCallback(
        (action: () => void) => {
            if (!locked) {
                action();
                return;
            }
            ask('captain', action);
        },
        [locked, ask],
    );

    const unlock = useCallback(() => {
        const reloadDesk = () => router.reload({ only: DESK_PROPS });
        if (!locked) {
            reloadDesk();
            return;
        }
        ask('captain', reloadDesk);
    }, [locked, ask]);

    const openFullLogin = useCallback(() => ask('full', () => router.visit(route('orders.index'))), [ask]);

    const submit = async (badge: string): Promise<string | null> => {
        const kind = mode ?? 'captain';
        try {
            await axios.post(route('captain.login'), { badge, kind });
        } catch (error) {
            return loginError(error);
        }

        const next = pending.current;
        pending.current = null;
        setMode(null);

        if (kind === 'full') {
            next?.();
            return null;
        }

        // Refresh the shared props (partial reload: never ends a session), then carry on.
        router.reload({ only: ['auth', 'captainMode'], onFinish: () => next?.() });

        return null;
    };

    const value = useMemo(() => ({ locked, guard, unlock, openFullLogin }), [locked, guard, unlock, openFullLogin]);

    return (
        <CaptainGateContext.Provider value={value}>
            {children}
            {/* Rendered outside CashierLayout, so it needs the cashier theme itself. */}
            <ConfigProvider direction="rtl" theme={cashierTheme}>
                <Modal
                    open={mode !== null}
                    onCancel={() => {
                        pending.current = null;
                        setMode(null);
                    }}
                    title={mode === 'full' ? 'الدخول إلى نقطة البيع' : 'امسح البادج للمتابعة'}
                    footer={null}
                    destroyOnHidden
                >
                    <BadgeScanForm onSubmit={submit} submitLabel="دخول" />
                </Modal>
            </ConfigProvider>
        </CaptainGateContext.Provider>
    );
}
