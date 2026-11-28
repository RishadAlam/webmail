import { Form, Head } from '@inertiajs/react';
import { useState } from 'react';
import {
    AuthActions,
    AuthCard,
    AuthField,
} from '@/components/webmail/auth-card';

export default function ResetPassword({
    email,
    passwordRules,
}: {
    email: string;
    passwordRules: string;
}) {
    const [show, setShow] = useState(false);
    return (
        <AuthCard
            title="Change password"
            account={email}
            description="Create a new password. You’ll sign in with it next, and your other devices will be signed out."
        >
            <Head title="Change password" />
            <Form action="/reset-password" method="post" resetOnError>
                {({ processing, errors }) => (
                    <>
                        <input
                            type="email"
                            name="username"
                            value={email}
                            autoComplete="username"
                            readOnly
                            hidden
                        />
                        <AuthField
                            id="new-password"
                            name="password"
                            label="New password"
                            type={show ? 'text' : 'password'}
                            autoComplete="new-password"
                            passwordrules={passwordRules}
                            minLength={8}
                            autoFocus
                            required
                            error={errors.password}
                            hint="Use 8 or more characters."
                        />
                        <AuthField
                            id="new-password-confirm"
                            name="password_confirmation"
                            label="Confirm new password"
                            type={show ? 'text' : 'password'}
                            autoComplete="new-password"
                            minLength={8}
                            required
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
                        <AuthActions
                            processing={processing}
                            submitLabel="Save password"
                        />
                    </>
                )}
            </Form>
        </AuthCard>
    );
}
