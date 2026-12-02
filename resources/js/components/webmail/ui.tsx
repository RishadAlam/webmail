import * as Dialog from '@radix-ui/react-dialog';
import * as DropdownMenu from '@radix-ui/react-dropdown-menu';
import { Check, X, type LucideIcon } from 'lucide-react';
import {
    useRef,
    useState,
    type ReactNode,
    type ButtonHTMLAttributes,
} from 'react';
import AppLogoIcon from '@/components/app-logo-icon';
import { PRODUCT_NAME, PRODUCT_BYLINE, PRODUCT_TITLE } from '@/lib/brand';
import { initials } from '@/lib/mail';
export function IconButton({
    icon: Icon,
    label,
    onClick,
    size = 19,
    ...props
}: {
    icon: LucideIcon;
    label: string;
    size?: number;
} & ButtonHTMLAttributes<HTMLButtonElement>) {
    return (
        <button
            type="button"
            className="icon-button"
            aria-label={label}
            title={label}
            {...props}
            onClick={(event) => {
                // Safari does not focus pointer-clicked buttons by default.
                // Sheets need the invoking control as a reliable return target.
                event.currentTarget.focus({ preventScroll: true });
                onClick?.(event);
            }}
        >
            <Icon size={size} strokeWidth={1.7} />
        </button>
    );
}
const avatarTones = [
    '#2d524a',
    '#1f5aa6',
    '#8e3b46',
    '#7a5200',
    '#0f6b73',
    '#4f5b6a',
];
export function avatarTone(name: string) {
    let hash = 0;
    for (let index = 0; index < name.length; index++)
        hash += name.charCodeAt(index);
    return avatarTones[hash % avatarTones.length];
}
export function Avatar({
    name,
    src,
    size = 32,
    className = '',
}: {
    name: string;
    src?: string | null;
    size?: number;
    className?: string;
}) {
    const tone = avatarTone(name);
    return (
        <span
            className={`avatar ${className}`}
            style={{
                width: size,
                height: size,
                fontSize: Math.round(size * 0.42),
                background: src ? undefined : tone,
            }}
            aria-hidden="true"
        >
            {src ? <img src={src} alt="" draggable={false} /> : initials(name)}
        </span>
    );
}
export function Brand() {
    return (
        <span className="brand" role="img" aria-label={PRODUCT_TITLE}>
            <AppLogoIcon className="brand-mark" />
            <span className="brand-wordmark" aria-hidden="true">
                <span>{PRODUCT_NAME}</span> <small>{PRODUCT_BYLINE}</small>
            </span>
        </span>
    );
}
export function Sheet({
    open,
    onClose,
    title,
    children,
    side = 'right',
    branded = false,
    scrim = true,
    closeLabel,
}: {
    open: boolean;
    onClose: () => void;
    title: string;
    closeLabel?: string;
    children: ReactNode;
    side?: 'right' | 'left' | 'bottom' | 'popover' | 'search';
    branded?: boolean;
    scrim?: boolean;
}) {
    const returnFocus = useRef<HTMLElement | null>(null);
    return (
        <Dialog.Root
            open={open}
            modal={scrim}
            onOpenChange={(value) => {
                if (!value) onClose();
            }}
        >
            <Dialog.Portal>
                {scrim && (
                    <Dialog.Overlay
                        className={`sheet-overlay ${side === 'popover' || side === 'search' ? 'sheet-overlay-clear' : ''}`}
                    />
                )}
                <Dialog.Content
                    className={`sheet sheet-${side} ${scrim ? '' : 'sheet-panel'}`}
                    aria-describedby={undefined}
                    onInteractOutside={
                        scrim ? undefined : (event) => event.preventDefault()
                    }
                    onOpenAutoFocus={() => {
                        returnFocus.current =
                            document.activeElement instanceof HTMLElement
                                ? document.activeElement
                                : null;
                    }}
                    onCloseAutoFocus={(event) => {
                        if (
                            document.activeElement instanceof Element &&
                            document.activeElement.closest(
                                '.sheet[role="dialog"][data-state="open"]',
                            )
                        ) {
                            event.preventDefault();
                            return;
                        }
                        if (returnFocus.current?.isConnected) {
                            event.preventDefault();
                            returnFocus.current.focus({ preventScroll: true });
                        } else {
                            const fallback =
                                document.querySelector<HTMLElement>(
                                    'main[tabindex="-1"]',
                                );
                            if (fallback) {
                                event.preventDefault();
                                fallback.focus({ preventScroll: true });
                            }
                        }
                    }}
                >
                    <div className="sheet-heading">
                        <Dialog.Title>
                            {branded ? <Brand /> : title}
                        </Dialog.Title>
                        <Dialog.Close asChild>
                            <IconButton
                                icon={X}
                                label={closeLabel ?? `Close ${title}`}
                            />
                        </Dialog.Close>
                    </div>
                    {children}
                </Dialog.Content>
            </Dialog.Portal>
        </Dialog.Root>
    );
}

export function Menu({
    icon: Icon,
    label,
    children,
    disabled,
}: {
    icon: LucideIcon;
    label: string;
    children: ReactNode;
    disabled?: boolean;
}) {
    return (
        <DropdownMenu.Root modal={false}>
            <DropdownMenu.Trigger asChild disabled={disabled}>
                <button
                    type="button"
                    className="icon-button"
                    aria-label={label}
                    title={label}
                >
                    <Icon size={19} strokeWidth={1.7} />
                </button>
            </DropdownMenu.Trigger>
            <DropdownMenu.Portal>
                <DropdownMenu.Content
                    className="menu-panel"
                    align="start"
                    sideOffset={4}
                    collisionPadding={12}
                >
                    {children}
                </DropdownMenu.Content>
            </DropdownMenu.Portal>
        </DropdownMenu.Root>
    );
}
export function MenuItem({
    icon: Icon,
    children,
    onSelect,
    danger = false,
    disabled = false,
}: {
    icon?: LucideIcon;
    children: ReactNode;
    onSelect: () => void;
    danger?: boolean;
    disabled?: boolean;
}) {
    return (
        <DropdownMenu.Item
            className={`menu-item ${danger ? 'menu-danger' : ''}`}
            onSelect={onSelect}
            disabled={disabled}
        >
            {Icon ? <Icon size={18} aria-hidden="true" /> : <span />}
            {children}
        </DropdownMenu.Item>
    );
}
export function MenuCheck({
    checked,
    children,
    onChange,
}: {
    checked: boolean | 'indeterminate';
    children: ReactNode;
    onChange: (checked: boolean) => void;
}) {
    return (
        <DropdownMenu.CheckboxItem
            className="menu-item"
            checked={checked}
            onCheckedChange={(value) => onChange(value === true)}
            onSelect={(event) => event.preventDefault()}
        >
            <span className="menu-check" aria-hidden="true">
                {checked === true ? <Check size={16} /> : checked ? '–' : ''}
            </span>
            {children}
        </DropdownMenu.CheckboxItem>
    );
}
export function MenuLabel({ children }: { children: ReactNode }) {
    return (
        <DropdownMenu.Label className="menu-label">
            {children}
        </DropdownMenu.Label>
    );
}
export function MenuSeparator() {
    return <DropdownMenu.Separator className="menu-separator" />;
}

/** The sender's verified logo or Gravatar, laid over the initials once it has loaded. */
export function SenderPhoto({ messageId }: { messageId: number }) {
    const [state, setState] = useState<'loading' | 'shown' | 'none'>('loading');
    if (state === 'none') return null;
    return (
        <img
            className={`sender-photo ${state === 'shown' ? 'shown' : ''}`}
            src={`/messages/${messageId}/sender-photo`}
            alt=""
            loading="lazy"
            decoding="async"
            draggable={false}
            onLoad={() => setState('shown')}
            onError={() => setState('none')}
        />
    );
}
