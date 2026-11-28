import { Form, Head, Link } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import {
    AuthActions,
    AuthCard,
    AuthField,
} from '@/components/webmail/auth-card';
import { OTP_MAX_LENGTH } from '@/hooks/use-two-factor-auth';
import { store } from '@/routes/two-factor/login';

export default function TwoFactorChallenge() {
    const [recovery, setRecovery] = useState(false);
    const [code, setCode] = useState('');
    const input = useRef<HTMLInputElement>(null);

    useEffect(() => input.current?.focus(), [recovery]);

    return (
        <AuthCard
            title="2-Step Verification"
            description={
                recovery
                    ? 'Enter one of the recovery codes you saved when you turned on 2-Step Verification. Each code works once.'
                    : 'To keep your account safe, WebMail wants to make sure it’s really you. Get a code from your authenticator app.'
            }
        >
            <Head title="2-Step Verification" />
            <Form {...store.form()} resetOnError>
                {({ errors, processing, clearErrors }) => (
                    <>
                        {recovery ? (
                            <AuthField
                                ref={input}
                                key="recovery"
                                id="recovery-code"
                                name="recovery_code"
                                label="Enter a recovery code"
                                autoComplete="off"
                                autoCapitalize="none"
                                spellCheck={false}
                                required
                                disabled={processing}
                                error={errors.recovery_code}
                            />
                        ) : (
                            <AuthField
                                ref={input}
                                key="code"
                                id="authentication-code"
                                name="code"
                                label="Enter code"
                                inputMode="numeric"
                                autoComplete="one-time-code"
                                maxLength={OTP_MAX_LENGTH}
                                pattern="[0-9]{6}"
                                value={code}
                                onChange={(event) =>
                                    setCode(
                                        event.target.value.replace(/\D/g, ''),
                                    )
                                }
                                required
                                disabled={processing}
                                error={errors.code}
                                hint="6-digit code from your authenticator app"
                            />
                        )}
                        <label className="signin-check">
                            <input
                                type="checkbox"
                                name="trust_device"
                                value="1"
                                defaultChecked
                            />
                            Don’t ask again on this device
                        </label>
                        <AuthActions
                            processing={processing}
                            secondary={
                                <button
                                    type="button"
                                    className="signin-text-button"
                                    onClick={() => {
                                        clearErrors();
                                        setCode('');
                                        setRecovery((value) => !value);
                                    }}
                                >
                                    {recovery
                                        ? 'Use your authenticator app'
                                        : 'Try another way'}
                                </button>
                            }
                        />
                    </>
                )}
            </Form>
            <p className="signin-note">
                Not you?{' '}
                <Link className="signin-inline-link" href="/login">
                    Use another account
                </Link>
            </p>
        </AuthCard>
    );
}
