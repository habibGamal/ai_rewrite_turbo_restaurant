import React, { useEffect, useRef, useState } from 'react';
import { router, usePage } from '@inertiajs/react';
import { Alert, Button, Input, InputRef } from 'antd';

interface BadgeScanFormProps {
    /** Route the scanned badge is posted to (an Inertia visit). */
    action?: string;
    /**
     * Instead of `action`: receives the badge and answers an error message,
     * or null when it worked. Used where the page must carry on by itself
     * after the login (captain mode).
     */
    onSubmit?: (badge: string) => Promise<string | null>;
    submitLabel: string;
    onDone?: () => void;
}

/**
 * Field for a badge code. The code is also the PIN: a barcode scanner types
 * it and presses Enter, or a person types 4 digits or more by hand and
 * presses Enter. It is masked because it is typed in front of others.
 */
export default function BadgeScanForm({ action, onSubmit, submitLabel, onDone }: BadgeScanFormProps) {
    const errors = usePage().props.errors as Record<string, string | undefined>;
    const [badge, setBadge] = useState('');
    const [processing, setProcessing] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const badgeRef = useRef<InputRef>(null);

    useEffect(() => {
        badgeRef.current?.focus();
    }, []);

    const reset = () => {
        setBadge('');
        badgeRef.current?.focus();
    };

    const submit = async () => {
        if (badge.trim() === '') return;
        setProcessing(true);

        if (onSubmit) {
            const failure = await onSubmit(badge.trim());
            setProcessing(false);
            if (failure) {
                setError(failure);
                reset();
            } else {
                setError(null);
                onDone?.();
            }
            return;
        }

        router.post(
            action ?? '',
            { badge: badge.trim() },
            {
                preserveState: true,
                onError: reset,
                onSuccess: () => onDone?.(),
                onFinish: () => setProcessing(false),
            },
        );
    };

    const shownError = error ?? errors.badge;

    return (
        <form
            onSubmit={(e) => {
                e.preventDefault();
                void submit();
            }}
            className="flex flex-col gap-3"
        >
            <Input.Password
                ref={badgeRef}
                size="large"
                placeholder="امسح البادج أو اكتب الرقم السري"
                value={badge}
                visibilityToggle={false}
                inputMode="numeric"
                autoComplete="off"
                onChange={(e) => setBadge(e.target.value)}
            />
            {shownError && <Alert type="error" showIcon message={shownError} />}
            <Button type="primary" htmlType="submit" size="large" loading={processing}>
                {submitLabel}
            </Button>
        </form>
    );
}
