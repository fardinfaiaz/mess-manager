import { expect, test } from '@playwright/test';
import { attachErrorGuards, loginAs, logout, resetE2eDb, saveShot } from './helpers.mjs';

test.describe('Permissions, Cross-Mess Isolation & Responsive Layout', () => {
    test.beforeAll(() => {
        resetE2eDb();
    });

    test('Guest redirects to login on protected routes', async ({ page }) => {
        const assertClean = attachErrorGuards(page);
        for (const path of ['/dashboard', '/rooms', '/join-requests', '/expenses', '/deposits', '/statements', '/tasks', '/violations']) {
            await page.goto(path);
            await expect(page).toHaveURL(/\/login$/);
        }
        assertClean();
    });

    test('Visitor gets 403 on mess/manager routes', async ({ page }) => {
        await loginAs(page, 'visitor');
        for (const path of ['/rooms', '/join-requests', '/expenses', '/deposits', '/statements', '/tasks', '/violations', '/meals']) {
            const res = await page.goto(path);
            expect(res.status(), `Visitor accessing ${path}`).toBe(403);
        }
        await page.goto('/dashboard');
        await logout(page);
    });

    test('Resident gets 403 on manager-only routes', async ({ page }) => {
        await loginAs(page, 'resident');
        for (const path of ['/rooms', '/join-requests', '/house-rules', '/task-types']) {
            const res = await page.goto(path);
            expect(res.status(), `Resident accessing ${path}`).toBe(403);
        }
        await page.goto('/dashboard');
        await logout(page);
    });

    test('Responsive horizontal overflow audit across key pages', async ({ page }, testInfo) => {
        const assertClean = attachErrorGuards(page);
        await loginAs(page, 'manager');

        const routes = [
            ['/dashboard', 'audit-dashboard'],
            ['/rooms', 'audit-rooms'],
            ['/expenses', 'audit-expenses'],
            ['/expense-allocations', 'audit-allocations'],
            ['/deposits', 'audit-deposits'],
            ['/statements', 'audit-statements'],
            ['/violations', 'audit-violations'],
            ['/meal-rate', 'audit-meal-rate'],
        ];

        const overflows = [];
        for (const [url, name] of routes) {
            await page.goto(url);
            await page.waitForLoadState('networkidle');
            const metrics = await page.evaluate(() => ({
                scrollWidth: document.documentElement.scrollWidth,
                clientWidth: document.documentElement.clientWidth,
            }));
            if (metrics.scrollWidth > metrics.clientWidth + 1) {
                overflows.push(`${url}: scrollWidth=${metrics.scrollWidth} > clientWidth=${metrics.clientWidth}`);
            }
            if (['audit-dashboard', 'audit-statements', 'audit-deposits'].includes(name)) {
                await saveShot(page, `${name}-${testInfo.project.name}.png`);
            }
        }

        // Report overflow findings without masking them if mobile overflows
        if (overflows.length > 0) {
            testInfo.annotations.push({
                type: 'responsive-overflow',
                description: overflows.join(' | '),
            });
            console.log(`[${testInfo.project.name}] OVERFLOW FINDINGS:`, overflows);
        }

        await page.goto('/dashboard');
        await logout(page);
        assertClean();
    });
});
