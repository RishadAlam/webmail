import { Form, Head, router } from '@inertiajs/react';
import { useState } from 'react';
import {
    AuthActions,
    AuthCard,
    AuthField,
} from '@/components/webmail/auth-card';

export default function ForgotPasswordCode({
    email,
    minutes,
}: {
    email: string;
    minutes: number;
}) {
    const [code, setCode] = useState('');
    const [resent, setResent] = useState(false);
    return (
        <AuthCard
            title="Account recovery"
            account={email}
            onAccount={() => router.visit('/forgot-password')}
            description={`If this account has a recovery email, we sent a 6-digit code to it. The code works for ${minutes} minutes.`}
        >
            <Head title="Account recovery" />
            {resent && (
                <p className="signin-status" role="status">
                    If the account has a recovery email, a new code is on its
                    way.
                </p>
            )}
            <Form action="/forgot-password/code" method="post">
                {({ processing, errors }) => (
                    <>
                        <AuthField
                            id="recovery-code"
                            name="code"
                            label="Enter code"
                            inputMode="numeric"
                            autoComplete="one-time-code"
                            maxLength={6}
                            value={code}
                            onChange={(event) =>
                                setCode(event.target.value.replace(/\D/g, ''))
                            }
                            autoFocus
                            required
                            error={errors.code}
                            hint="Check spam if it isn’t in your inbox."
                        />
                        <AuthActions
                            processing={processing}
                            secondary={
                                <button
                                    type="button"
                                    className="signin-text-button"
                                    onClick={() =>
                                        router.post(
                                            '/forgot-password',
                                            { email },
                                            {
                                                preserveState: true,
                                                onSuccess: () =>
                                                    setResent(true),
                                            },
                                        )
                                    }
                                >
                                    Send a new code
                                </button>
                            }
                        />
                    </>
                )}
            </Form>
            <p className="signin-note">
                No recovery email on this account? Ask your administrator to
                reset your password.
            </p>
        </AuthCard>
    );
}
