import fs from 'node:fs';
import path from 'node:path';
import { expect, test } from '@playwright/test';
import { E2E_ACCOUNTS, E2E_SCREENSHOT_DIR } from './env.mjs';
import { resetE2eDb } from './helpers.mjs';

test.beforeAll(() => {
    fs.mkdirSync(E2E_SCREENSHOT_DIR, { recursive: true });
    resetE2eDb();
});

function attachErrorGuards(page) {
    const consoleErrors = [];
    const pageErrors = [];
    const serverErrors = [];

    page.on('console', (msg) => {
        if (msg.type() === 'error') {
            consoleErrors.push(msg.text());
        }
    });
    page.on('pageerror', (err) => {
        pageErrors.push(String(err));
    });
    page.on('response', (res) => {
        if (res.status() >= 500) {
            serverErrors.push(`${res.status()} ${res.url()}`);
        }
    });

    return () => {
        expect(serverErrors, 'Unexpected HTTP 5xx responses').toEqual([]);
        expect(pageErrors, 'Unexpected uncaught page errors').toEqual([]);
        expect(consoleErrors, 'Unexpected console errors').toEqual([]);
    };
}

test('guest lands on login page and captures screenshot', async ({ page }, testInfo) => {
    const assertClean = attachErrorGuards(page);

    await page.goto('/');
    await expect(page).toHaveURL(/\/login$/);
    await expect(page.getByRole('heading', { name: 'Log in' })).toBeVisible();
    await expect(page.getByLabel('Email')).toBeVisible();
    await expect(page.getByLabel('Password')).toBeVisible();

    await page.screenshot({
        path: path.join(E2E_SCREENSHOT_DIR, `smoke-login-${testInfo.project.name}.png`),
        fullPage: true,
    });

    assertClean();
});

test('manager logs in, navigates dashboard, and logs out cleanly', async ({ page }, testInfo) => {
    const assertClean = attachErrorGuards(page);
    const manager = E2E_ACCOUNTS.manager;

    await page.goto('/login');
    await page.getByLabel('Email').fill(manager.email);
    await page.getByLabel('Password').fill(manager.password);
    await page.getByRole('button', { name: 'Log in' }).click();

    await expect(page).toHaveURL(/\/dashboard$/);
    await expect(page.locator('main').getByText('E2E Demo Mess')).toBeVisible();
    await expect(page.getByText('Your role: Manager')).toBeVisible();

    await page.screenshot({
        path: path.join(E2E_SCREENSHOT_DIR, `smoke-dashboard-${testInfo.project.name}.png`),
        fullPage: true,
    });

    await page.getByRole('button', { name: 'Log out' }).click();
    await expect(page).toHaveURL(/\/login$/);

    assertClean();
});

test('visitor without a mess sees onboarding actions', async ({ page }) => {
    const assertClean = attachErrorGuards(page);
    const visitor = E2E_ACCOUNTS.visitor;

    await page.goto('/login');
    await page.getByLabel('Email').fill(visitor.email);
    await page.getByLabel('Password').fill(visitor.password);
    await page.getByRole('button', { name: 'Log in' }).click();

    await expect(page).toHaveURL(/\/dashboard$/);
    await expect(page.getByText('You are not part of a mess yet.')).toBeVisible();
    await expect(page.getByRole('link', { name: 'Find a mess to join' })).toBeVisible();
    await expect(page.getByRole('link', { name: 'Create a new mess' })).toHaveCount(0);

    await page.getByRole('button', { name: 'Log out' }).click();
    await expect(page).toHaveURL(/\/login$/);

    assertClean();
});
