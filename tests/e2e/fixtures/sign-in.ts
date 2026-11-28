import type { Page } from '@playwright/test';

export async function signIn(page: Page, email: string, password: string) {
    await page.getByLabel('Email', { exact: true }).fill(email);
    await page.getByRole('button', { name: 'Next', exact: true }).click();
    await page
        .getByLabel('Enter your password', { exact: true })
        .fill(password);
    await page.getByRole('button', { name: 'Next', exact: true }).click();
}

export async function enterCode(page: Page, code: string, trust = false) {
    await page.getByLabel('Enter code', { exact: true }).fill(code);
    await page
        .getByRole('checkbox', { name: 'Don’t ask again on this device' })
        .setChecked(trust);
    await page.getByRole('button', { name: 'Next', exact: true }).click();
}
