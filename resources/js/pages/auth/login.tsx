import { Form, Head, router } from '@inertiajs/react';
import { UserRound } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import {
    AuthActions,
    AuthCard,
    AuthField,
    AuthTextLink,
} from '@/components/webmail/auth-card';

type Account = { id: number; name: string; email: string };
type Step = 'choose' | 'email' | 'password';

export default function Login({
    status,
    email: initialEmail = '',
    auth,
}: {
    status?: string;
    canResetPassword: boolean;
    email?: string;
    auth?: { accounts?: Account[] };
}) {
    const accounts = auth?.accounts ?? [];
    const [step, setStep] = useState<Step>(
        initialEmail ? 'password' : accounts.length ? 'choose' : 'email',
    );
    const [email, setEmail] = useState(initialEmail);
    const [emailError, setEmailError] = useState('');
    const [showPassword, setShowPassword] = useState(false);
    const emailInput = useRef<HTMLInputElement>(null);
    const passwordInput = useRef<HTMLInputElement>(null);

    useEffect(() => {
        const canonical = () => {
            if (
                location.pathname.startsWith('/mail') ||
                location.pathname.startsWith('/admin')
            )
                location.replace('/login');
        };
        canonical();
        window.addEventListener('popstate', canonical);
        return () => window.removeEventListener('popstate', canonical);
    }, []);

    useEffect(() => {
        if (step === 'email') emailInput.current?.focus();
        if (step === 'password') passwordInput.current?.focus();
    }, [step]);

    const useAnotherAccount = () => {
        setEmail('');
        setShowPassword(false);
        setStep('email');
    };

    if (step === 'choose') {
        return (
            <AuthCard
                title="Choose an account"
                description="to continue to WebMail"
            >
                <Head title="Choose an account" />
                {status && (
                    <p className="signin-status" role="status">
                        {status}
                    </p>
                )}
                <ul className="signin-accounts">
                    {accounts.map((account) => (
                        <li key={account.id}>
                            <button
                                type="button"
                                className="signin-account"
                                onClick={() =>
                                    router.post(
                                        `/accounts/${account.id}/switch`,
                                    )
                                }
                            >
                                <span
                                    className="signin-chip-avatar"
                                    aria-hidden="true"
                                >
                                    {account.name.charAt(0).toUpperCase()}
                                </span>
                                <span>
                                    <strong>{account.name}</strong>
                                    <small>{account.email}</small>
                                </span>
                            </button>
                        </li>
                    ))}
                    <li>
                        <button
                            type="button"
                            className="signin-account"
                            onClick={useAnotherAccount}
                        >
                            <span
                                className="signin-account-other"
                                aria-hidden="true"
                            >
                                <UserRound size={20} />
                            </span>
                            <span>
                                <strong>Use another account</strong>
                            </span>
                        </button>
                    </li>
                </ul>
            </AuthCard>
        );
    }

    if (step === 'email') {
        return (
            <AuthCard title="Sign in" description="to continue to WebMail">
                <Head title="Sign in" />
                {status && (
                    <p className="signin-status" role="status">
                        {status}
                    </p>
                )}
                <form
                    noValidate
                    onSubmit={(event) => {
                        event.preventDefault();
                        const value = email.trim();
                        if (!value) {
                            setEmailError('Enter an email address');
                            emailInput.current?.focus();
                            return;
                        }
                        if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(value)) {
                            setEmailError('Enter a valid email address');
                            emailInput.current?.focus();
                            return;
                        }
                        setEmail(value);
                        setEmailError('');
                        setStep('password');
                    }}
                >
                    <AuthField
                        ref={emailInput}
                        id="signin-email"
                        label="Email"
                        type="email"
                        inputMode="email"
                        autoComplete="username"
                        autoCapitalize="none"
                        spellCheck={false}
                        value={email}
                        onChange={(event) => setEmail(event.target.value)}
                        error={emailError}
                    />
                    <p className="signin-note">
                        Accounts are created by your administrator. Ask them if
                        you don’t have one.
                    </p>
                    <AuthActions
                        secondary={
                            accounts.length ? (
                                <button
                                    type="button"
                                    className="signin-text-button"
                                    onClick={() => setStep('choose')}
                                >
                                    Choose an account
                                </button>
                            ) : (
                                <AuthTextLink href="/forgot-password">
                                    Forgot password?
                                </AuthTextLink>
                            )
                        }
                    />
                </form>
            </AuthCard>
        );
    }

    return (
        <AuthCard
            title="Welcome"
            account={email}
            onAccount={
                accounts.length ? () => setStep('choose') : useAnotherAccount
            }
        >
            <Head title="Sign in" />
            {status && (
                <p className="signin-status" role="status">
                    {status}
                </p>
            )}
            <Form
                action="/login"
                method="post"
                resetOnSuccess={['password']}
                onError={() => passwordInput.current?.focus()}
            >
                {({ processing, errors }) => (
                    <>
                        <input
                            type="email"
                            name="email"
                            value={email}
                            autoComplete="username"
                            readOnly
                            hidden
                        />
                        <AuthField
                            ref={passwordInput}
                            id="signin-password"
                            name="password"
                            label="Enter your password"
                            type={showPassword ? 'text' : 'password'}
                            autoComplete="current-password"
                            required
                            error={errors.password ?? errors.email}
                        />
                        <label className="signin-check">
                            <input
                                type="checkbox"
                                checked={showPassword}
                                onChange={(event) =>
                                    setShowPassword(event.target.checked)
                                }
                            />
                            Show password
                        </label>
                        <label className="signin-check">
                            <input
                                type="checkbox"
                                name="remember"
                                value="1"
                                defaultChecked
                            />
                            Stay signed in on this device
                        </label>
                        <AuthActions
                            processing={processing}
                            secondary={
                                <AuthTextLink
                                    href={`/forgot-password?email=${encodeURIComponent(email)}`}
                                >
                                    Forgot password?
                                </AuthTextLink>
                            }
                        />
                    </>
                )}
            </Form>
        </AuthCard>
    );
}
