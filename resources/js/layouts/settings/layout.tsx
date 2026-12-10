import { Link, usePage } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import { useEffect, useRef, type PropsWithChildren } from 'react';
import { useCurrentUrl } from '@/hooks/use-current-url';
import { useMailNavigation } from '@/lib/mail-navigation';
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
    const mcpEnabled = Boolean(usePage().props.mcp_enabled);
    const navItems = mcpEnabled
        ? [
              ...sidebarNavItems,
              {
                  title: 'Connected apps',
                  href: '/settings/connected-apps',
                  icon: null,
              },
          ]
        : sidebarNavItems;
    const navigation = useMailNavigation();
    const tabs = useRef<HTMLElement>(null);
    useEffect(() => {
        tabs.current
            ?.querySelector('[aria-current="page"]')
            ?.scrollIntoView({ block: 'nearest', inline: 'nearest' });
    }, []);

    return (
        <div className="settings-layout">
            <div className="settings-title-row">
                <Link
                    href={navigation.location?.url ?? '/mail'}
                    className="icon-button"
                    aria-label="Back to mail"
                    title="Back to mail"
                >
                    <ArrowLeft size={20} strokeWidth={1.7} />
                </Link>
                <h1 className="settings-title">Settings</h1>
            </div>
            <nav ref={tabs} className="settings-tabs" aria-label="Settings">
                {navItems.map((item, index) => (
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
