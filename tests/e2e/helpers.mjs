import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { expect } from '@playwright/test';
import { E2E_ACCOUNTS, E2E_DB_PATH, E2E_SCREENSHOT_DIR, REPO_ROOT } from './env.mjs';

export function resetE2eDb() {
    const script = path.join(REPO_ROOT, 'tests', 'e2e', 'reset-db.php');
    execFileSync('php', [script], {
        cwd: REPO_ROOT,
        env: {
            ...process.env,
            DB_CONNECTION: 'sqlite',
            DB_DATABASE: E2E_DB_PATH,
        },
        stdio: 'pipe',
    });
}

export function queryE2eDb(sql) {
    const php = `
        $pdo = new PDO('sqlite:' . getenv('DB_DATABASE'));
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $stmt = $pdo->query(getenv('E2E_SQL'));
        echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
    `;
    const out = execFileSync('php', ['-r', php], {
        cwd: REPO_ROOT,
        env: {
            ...process.env,
            DB_DATABASE: E2E_DB_PATH,
            E2E_SQL: sql,
        },
        encoding: 'utf8',
    });
    return JSON.parse(out);
}

export function attachErrorGuards(page) {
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

export async function loginAs(page, accountOrRole) {
    const acc = typeof accountOrRole === 'string' ? E2E_ACCOUNTS[accountOrRole] : accountOrRole;
    await page.goto('/login');
    await page.getByLabel('Email').fill(acc.email);
    await page.getByLabel('Password').fill(acc.password);
    await page.getByRole('button', { name: 'Log in' }).click();
    await expect(page).toHaveURL(/\/dashboard$/);
}

export async function logout(page) {
    // F3/F4 pages are standalone HTML without the shared nav (no Log out button), so return to the dashboard first.
    if ((await page.getByRole('button', { name: 'Log out' }).count()) === 0) {
        await page.goto('/dashboard');
    }
    const btn = page.getByRole('button', { name: 'Log out' });
    if (await btn.count()) {
        await btn.click();
        await expect(page).toHaveURL(/\/login$/);
    }
}

export async function saveShot(page, name) {
    fs.mkdirSync(E2E_SCREENSHOT_DIR, { recursive: true });
    await page.screenshot({
        path: path.join(E2E_SCREENSHOT_DIR, name),
        fullPage: true,
    });
}

export function todayIso() {
    const d = new Date();
    const y = d.getFullYear();
    const m = String(d.getMonth() + 1).padStart(2, '0');
    const day = String(d.getDate()).padStart(2, '0');
    return `${y}-${m}-${day}`;
}

export function addDaysIso(days) {
    const d = new Date();
    d.setDate(d.getDate() + days);
    const y = d.getFullYear();
    const m = String(d.getMonth() + 1).padStart(2, '0');
    const day = String(d.getDate()).padStart(2, '0');
    return `${y}-${m}-${day}`;
}
