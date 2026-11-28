import { Link } from '@inertiajs/react';
import type { PropsWithChildren } from 'react';
import { useCurrentUrl } from '@/hooks/use-current-url';
import { cn, toUrl } from '@/lib/utils';
import { edit } from '@/routes/profile';
import { edit as editSecurity } from '@/routes/security';
import type { NavItem } from '@/types';

const sidebarNavItems: NavItem[] = [
    {
        title: 'General',
        href: '/settings/mail',
        icon: null,
    },
    {
        title: 'Labels & filters',
        href: '/settings/organization',
        icon: null,
    },
    {
        title: 'Account',
        href: edit(),
        icon: null,
    },
    {
        title: 'Security',
        href: editSecurity(),
        icon: null,
    },
    {
        title: 'Themes',
        href: '/settings/themes',
        icon: null,
    },
];

export default function SettingsLayout({ children }: PropsWithChildren) {
    const { isCurrentOrParentUrl } = useCurrentUrl();

    return (
        <div className="settings-layout py-6">
            <h1 className="settings-title">Settings</h1>
            <nav className="settings-tabs" aria-label="Settings">
                {sidebarNavItems.map((item, index) => (
                    <Link
                        key={`${toUrl(item.href)}-${index}`}
                        href={item.href}
                        className={cn({
                            current: isCurrentOrParentUrl(item.href),
                        })}
                        aria-current={
                            isCurrentOrParentUrl(item.href) ? 'page' : undefined
                        }
                    >
                        {item.title}
                    </Link>
                ))}
            </nav>
            <section className="settings-content space-y-12">
                {children}
            </section>
            <a
                className="setup-guide-link"
                href="/help/setup"
                target="_blank"
                rel="noopener noreferrer"
            >
                Setup guide{' '}
                <span className="sr-only">(opens in a new tab)</span>
            </a>
        </div>
    );
}
