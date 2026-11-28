import { Form, Head, usePage } from '@inertiajs/react';
import { useState } from 'react';
import {
    AuthActions,
    AuthCard,
    AuthField,
} from '@/components/webmail/auth-card';
import { store } from '@/routes/password/confirm';
/* @chisel-passkeys */
import {
    index as confirmOptions,
    store as confirmStore,
} from '@/actions/Laravel/Passkeys/Http/Controllers/PasskeyConfirmationController';
import PasskeyVerify from '@/components/passkey-verify';
/* @end-chisel-passkeys */

export default function ConfirmPassword() {
    const [show, setShow] = useState(false);
    const email = (usePage().props.auth as { user?: { email: string } }).user
        ?.email;
    return (
        <AuthCard
            title="Verify it’s you"
            account={email}
            description="To continue, first confirm your password."
        >
            <Head title="Verify it’s you" />

            {/* @chisel-passkeys */}
            <PasskeyVerify
                routes={{
                    options: confirmOptions(),
                    submit: confirmStore(),
                }}
                label="Confirm with passkey"
                loadingLabel="Confirming..."
                separator="Or confirm with password"
            />
            {/* @end-chisel-passkeys */}

            <Form {...store.form()} resetOnSuccess={['password']}>
                {({ processing, errors }) => (
                    <>
                        <input
                            type="email"
                            name="username"
                            value={email ?? ''}
                            autoComplete="username"
                            readOnly
                            hidden
                        />
                        <AuthField
                            id="password"
                            name="password"
                            label="Enter your password"
                            type={show ? 'text' : 'password'}
                            autoComplete="current-password"
                            autoFocus
                            required
                            error={errors.password}
                        />
                        <label className="signin-check">
                            <input
                                type="checkbox"
                                checked={show}
                                onChange={(event) =>
                                    setShow(event.target.checked)
                                }
                            />
                            Show password
                        </label>
                        <AuthActions processing={processing} />
                    </>
                )}
            </Form>
        </AuthCard>
    );
}
