import { Form, Head } from '@inertiajs/react';
import {
    AuthActions,
    AuthCard,
    AuthField,
    AuthTextLink,
} from '@/components/webmail/auth-card';

export default function ForgotPassword({ email = '' }: { email?: string }) {
    return (
        <AuthCard
            title="Account recovery"
            description="Enter the email you use for WebMail. We’ll send a code to the recovery email you added to that account."
        >
            <Head title="Account recovery" />
            <Form action="/forgot-password" method="post">
                {({ processing, errors }) => (
                    <>
                        <AuthField
                            id="recovery-account-email"
                            name="email"
                            label="Email"
                            type="email"
                            inputMode="email"
                            autoComplete="username"
                            autoCapitalize="none"
                            spellCheck={false}
                            defaultValue={email}
                            autoFocus
                            required
                            error={errors.email}
                        />
                        <AuthActions
                            processing={processing}
                            secondary={
                                <AuthTextLink href="/login">
                                    Back to sign in
                                </AuthTextLink>
                            }
                        />
                    </>
                )}
            </Form>
        </AuthCard>
    );
}
