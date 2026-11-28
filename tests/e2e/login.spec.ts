import { signIn } from './fixtures/sign-in';
import { test, expect } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';

test.use({ storageState: { cookies: [], origins: [] } });

test.beforeEach(async ({ page }) => {
    await page.goto('/login');
});

test('sign-in asks for the email first, then the password, and keeps the account visible', async ({
    page,
}) => {
    const email = page.getByLabel('Email', { exact: true });
    await expect(email).toBeFocused();
    await page.getByRole('button', { name: 'Next', exact: true }).click();
    await expect(email).toHaveAccessibleDescription('Enter an email address');
    await email.fill('not-an-address');
    await email.press('Enter');
    await expect(email).toHaveAccessibleDescription(
        'Enter a valid email address',
    );
    await email.fill('signin@webmail.test');
    await email.press('Enter');

    await expect(
        page.getByRole('heading', { name: 'Welcome', exact: true }),
    ).toBeVisible();
    await expect(
        page.getByRole('button', {
            name: /signin@webmail\.test.*use a different account/,
        }),
    ).toBeVisible();
    const password = page.getByLabel('Enter your password', { exact: true });
    await expect(password).toBeFocused();
    await password.fill('password');
    await page.getByRole('checkbox', { name: 'Show password' }).check();
    await expect(password).toHaveAttribute('type', 'text');
    await page.getByRole('checkbox', { name: 'Show password' }).uncheck();
    await expect(password).toHaveAttribute('type', 'password');
    await password.press('Enter');
    await expect(
        page.getByRole('heading', { name: 'Inbox', exact: true }),
    ).toBeVisible();
});

test('a wrong password is announced on the password field and can be retried', async ({
    page,
}) => {
    await signIn(page, 'signin@webmail.test', 'incorrect-fictional-password');
    const password = page.getByLabel('Enter your password', { exact: true });
    await expect(page.getByRole('alert')).toBeVisible();
    await expect(password).toHaveAttribute('aria-invalid', 'true');
    await expect(password).toHaveAccessibleDescription(/credentials/i);
    await expect(password).toBeFocused();
    await password.fill('password');
    await password.press('Enter');
    await expect(
        page.getByRole('heading', { name: 'Inbox', exact: true }),
    ).toBeVisible();
});

test('forgot password goes to account recovery with the email kept and reveals no account details', async ({
    page,
}) => {
    await page.getByLabel('Email', { exact: true }).fill('signin@webmail.test');
    await page.getByRole('button', { name: 'Next', exact: true }).click();
    await page.getByRole('link', { name: 'Forgot password?' }).click();
    await expect(
        page.getByRole('heading', { name: 'Account recovery', exact: true }),
    ).toBeVisible();
    await expect(page.getByLabel('Email', { exact: true })).toHaveValue(
        'signin@webmail.test',
    );
    await page.getByRole('button', { name: 'Next', exact: true }).click();
    await expect(page).toHaveURL(/\/forgot-password\/code$/);
    await expect(
        page.getByText(/If this account has a recovery email/),
    ).toBeVisible();
    const code = page.getByLabel('Enter code', { exact: true });
    await code.fill('000000');
    await code.press('Enter');
    await expect(code).toHaveAccessibleDescription(/Wrong code/);
    expect((await new AxeBuilder({ page }).analyze()).violations).toEqual([]);
    await page.goto('/reset-password');
    await expect(page).toHaveURL(/\/forgot-password$/);
});

test('people can add a second account and switch between them from the account menu', async ({
    page,
}) => {
    await signIn(page, 'signin@webmail.test', 'password');
    await expect(
        page.getByRole('heading', { name: 'Inbox', exact: true }),
    ).toBeVisible();
    await page
        .getByRole('button', { name: /Account and mailboxes/ })
        .last()
        .click();
    await page.getByRole('button', { name: 'Add another account' }).click();

    await expect(
        page.getByRole('heading', { name: 'Choose an account', exact: true }),
    ).toBeVisible();
    await page.getByRole('button', { name: 'Use another account' }).click();
    await signIn(page, 'mira@webmail.test', 'password');
    await expect(
        page.getByRole('heading', { name: 'Inbox', exact: true }),
    ).toBeVisible();

    await page
        .getByRole('button', { name: /Account and mailboxes/ })
        .last()
        .click();
    await expect(
        page.getByRole('button', { name: 'Sign out of all accounts' }),
    ).toBeVisible();
    await page.getByRole('button', { name: /signin@webmail\.test/ }).click();
    await expect(
        page.getByRole('heading', { name: 'Inbox', exact: true }),
    ).toBeVisible();
    await page
        .getByRole('button', { name: /Account and mailboxes/ })
        .last()
        .click();
    await expect(page.getByText('signin@webmail.test').first()).toBeVisible();
    await expect(
        page.getByRole('button', { name: /mira@webmail\.test/ }),
    ).toBeVisible();
});

test('sign-in is accessible and readable across themes, mobile widths, and enlarged text', async ({
    page,
}, info) => {
    for (const [name, width, height, scheme] of [
        ['desktop', 1440, 960, 'light'],
        ['mobile', 390, 844, 'light'],
        ['narrow', 320, 740, 'light'],
        ['dark', 1440, 960, 'dark'],
    ] as const) {
        await page.goto('/login');
        await page.setViewportSize({ width, height });
        await page.emulateMedia({
            colorScheme: scheme,
            reducedMotion: 'reduce',
        });
        for (const step of ['email', 'password'] as const) {
            if (step === 'password') {
                await page
                    .getByLabel('Email', { exact: true })
                    .fill('signin@webmail.test');
                await page
                    .getByRole('button', { name: 'Next', exact: true })
                    .click();
                await expect(
                    page.getByLabel('Enter your password', { exact: true }),
                ).toBeVisible();
            }
            expect(
                await page.evaluate(
                    () =>
                        document.documentElement.scrollWidth <=
                        window.innerWidth,
                ),
            ).toBe(true);
            expect(
                (await new AxeBuilder({ page }).analyze()).violations,
            ).toEqual([]);
            await page.screenshot({
                path: info.outputPath(`login-${name}-${step}.png`),
                fullPage: true,
                animations: 'disabled',
            });
        }
    }
    await page.goto('/login');
    await page.setViewportSize({ width: 320, height: 740 });
    await page.emulateMedia({ colorScheme: 'light' });
    await page.addStyleTag({ content: 'html { font-size: 200% !important; }' });
    expect(
        await page.evaluate(
            () => document.documentElement.scrollWidth <= window.innerWidth,
        ),
    ).toBe(true);
    await page.screenshot({
        path: info.outputPath('login-enlarged.png'),
        fullPage: true,
        animations: 'disabled',
    });
});
