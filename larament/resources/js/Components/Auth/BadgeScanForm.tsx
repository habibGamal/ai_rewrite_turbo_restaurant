import React, { useEffect, useRef, useState } from 'react';
import { router, usePage } from '@inertiajs/react';
import { Alert, Button, Input, InputRef } from 'antd';

interface BadgeScanFormProps {
    /** Route the scanned badge is posted to. */
    action: string;
    submitLabel: string;
    onDone?: () => void;
}

/**
 * Field for a badge code. The code is also the PIN: a barcode scanner types
 * it and presses Enter, or a person types 4 digits or more by hand and
 * presses Enter. It is masked because it is typed in front of others.
 */
export default function BadgeScanForm({ action, submitLabel, onDone }: BadgeScanFormProps) {
    const errors = usePage().props.errors as Record<string, string | undefined>;
    const [badge, setBadge] = useState('');
    const [processing, setProcessing] = useState(false);
    const badgeRef = useRef<InputRef>(null);

    useEffect(() => {
        badgeRef.current?.focus();
    }, []);

    const submit = () => {
        if (badge.trim() === '') return;
        setProcessing(true);
        router.post(
            action,
            { badge: badge.trim() },
            {
                preserveState: true,
                onError: () => {
                    setBadge('');
                    badgeRef.current?.focus();
                },
                onSuccess: () => onDone?.(),
                onFinish: () => setProcessing(false),
            },
        );
    };

    return (
        <form
            onSubmit={(e) => {
                e.preventDefault();
                submit();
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
            {errors.badge && <Alert type="error" showIcon message={errors.badge} />}
            <Button type="primary" htmlType="submit" size="large" loading={processing}>
                {submitLabel}
            </Button>
        </form>
    );
}
