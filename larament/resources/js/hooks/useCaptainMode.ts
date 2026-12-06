import { useEffect, useRef } from 'react';
import { router, usePage } from '@inertiajs/react';
import type { CaptainModeProps, PageProps } from '@/types';

/** «وضع الكابتن» props, or null while the vendor flag is off. */
export function useCaptainMode(): CaptainModeProps | null {
    const { captainMode } = usePage<PageProps>().props;

    return captainMode ?? null;
}

/** End the session on a captain station and return to the locked screen. */
export function endCaptainSession(): void {
    router.post(route('captain.logout'));
}

const ACTIVITY_EVENTS = ['pointerdown', 'pointermove', 'keydown', 'touchstart', 'wheel'] as const;

/**
 * Calls onIdle once nobody touched the screen for `minutes`. A coarse
 * interval compares timestamps, so pointer moves only store a number.
 */
export function useIdleTimeout(enabled: boolean, minutes: number, onIdle: () => void): void {
    const last = useRef(Date.now());
    const callback = useRef(onIdle);
    callback.current = onIdle;

    useEffect(() => {
        if (!enabled) {
            return;
        }

        last.current = Date.now();
        const touch = () => {
            last.current = Date.now();
        };
        ACTIVITY_EVENTS.forEach((event) => window.addEventListener(event, touch, { passive: true }));

        const timer = window.setInterval(() => {
            if (Date.now() - last.current >= minutes * 60_000) {
                last.current = Date.now();
                callback.current();
            }
        }, 5_000);

        return () => {
            ACTIVITY_EVENTS.forEach((event) => window.removeEventListener(event, touch));
            window.clearInterval(timer);
        };
    }, [enabled, minutes]);
}
