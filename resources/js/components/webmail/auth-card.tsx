import { Link } from '@inertiajs/react';
import { ChevronDown } from 'lucide-react';
import type { InputHTMLAttributes, ReactNode } from 'react';
import { forwardRef, useId } from 'react';
import { Brand } from '@/components/webmail/ui';

export function AuthCard({
    title,
    description,
    account,
    onAccount,
    children,
}: {
    title: string;
    description?: ReactNode;
    account?: string;
    onAccount?: () => void;
    children: ReactNode;
}) {
    return (
        <main className="signin-page">
            <div className="signin-card">
                <header className="signin-intro">
                    <Brand />
                    <h1 id="signin-heading">{title}</h1>
                    {account && (
                        <AccountChip email={account} onClick={onAccount} />
                    )}
                    {description && (
                        <p className="signin-description">{description}</p>
                    )}
                </header>
                <section
                    className="signin-body"
                    aria-labelledby="signin-heading"
                >
                    {children}
                </section>
            </div>
            <footer className="signin-footer">
                <span>WebMail by Hookstack</span>
                <nav aria-label="Sign-in help">
                    <a href="/help/setup">Help</a>
                </nav>
            </footer>
        </main>
    );
}

export function AccountChip({
    email,
    onClick,
}: {
    email: string;
    onClick?: () => void;
}) {
    const content = (
        <>
            <span className="signin-chip-avatar" aria-hidden="true">
                {email.charAt(0).toUpperCase()}
            </span>
            <span className="signin-chip-email">{email}</span>
            {onClick && (
                <>
                    <span className="sr-only">, use a different account</span>
                    <ChevronDown size={18} aria-hidden="true" />
                </>
            )}
        </>
    );
    return onClick ? (
        <button type="button" className="signin-chip" onClick={onClick}>
            {content}
        </button>
    ) : (
        <span className="signin-chip">{content}</span>
    );
}

type FieldProps = InputHTMLAttributes<HTMLInputElement> & {
    label: string;
    error?: string;
    hint?: ReactNode;
};

export const AuthField = forwardRef<HTMLInputElement, FieldProps>(
    function AuthField({ label, error, hint, id, ...input }, ref) {
        const fallback = useId();
        const fieldId = id ?? fallback;
        const describedBy =
            [error && `${fieldId}-error`, hint && `${fieldId}-hint`]
                .filter(Boolean)
                .join(' ') || undefined;
        return (
            <div className="signin-field" data-invalid={error ? '' : undefined}>
                <div className="signin-outline">
                    <input
                        ref={ref}
                        id={fieldId}
                        placeholder=" "
                        aria-invalid={Boolean(error)}
                        aria-describedby={describedBy}
                        {...input}
                    />
                    <label htmlFor={fieldId}>{label}</label>
                </div>
                {error && (
                    <p
                        id={`${fieldId}-error`}
                        className="signin-error"
                        role="alert"
                    >
                        {error}
                    </p>
                )}
                {hint && !error && (
                    <p id={`${fieldId}-hint`} className="signin-hint">
                        {hint}
                    </p>
                )}
            </div>
        );
    },
);

export function AuthActions({
    secondary,
    submitLabel = 'Next',
    processing = false,
}: {
    secondary?: ReactNode;
    submitLabel?: string;
    processing?: boolean;
}) {
    return (
        <div className="signin-actions">
            <div className="signin-secondary">{secondary}</div>
            <button
                className="signin-next"
                type="submit"
                disabled={processing}
                aria-busy={processing}
            >
                {submitLabel}
            </button>
        </div>
    );
}

export function AuthTextLink({
    href,
    children,
}: {
    href: string;
    children: ReactNode;
}) {
    return (
        <Link className="signin-text-button" href={href}>
            {children}
        </Link>
    );
}
