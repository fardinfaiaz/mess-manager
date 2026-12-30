import { expect, test } from '@playwright/test';
import { attachErrorGuards, loginAs, logout, queryE2eDb, resetE2eDb } from './helpers.mjs';

test.describe.serial('Manager Role Transfer (Desktop)', () => {
    test.beforeAll(() => {
        resetE2eDb();
    });

    test('Manager transfers role to Resident with confirmation, old manager becomes Resident, new manager accesses /rooms', async ({ page }) => {
        const assertClean = attachErrorGuards(page);

        await loginAs(page, 'manager');
        await page.goto('/rooms');
        await expect(page.getByText('Transfer manager role')).toBeVisible();

        // Transfer to E2E Resident (membership_id=3) and verify confirmation dialog runs
        let dialogSeen = false;
        page.once('dialog', async (d) => {
            dialogSeen = true;
            await d.accept();
        });

        await page.locator('#transfer_membership_id').selectOption('3');
        await page.getByRole('button', { name: 'Transfer management' }).click();

        await expect(page).toHaveURL(/\/dashboard$/);
        expect(dialogSeen).toBe(true);
        await expect(page.locator('.flash-success')).toContainText('Management transferred to E2E Resident');
        await expect(page.getByText('Your role: Resident')).toBeVisible();

        // Old manager is now blocked from /rooms
        const oldManagerRoomsRes = await page.goto('/rooms');
        expect(oldManagerRoomsRes.status()).toBe(403);
        await page.goto('/dashboard');
        await logout(page);

        // Verify DB roles
        const roles = queryE2eDb("SELECT user_id, role, status FROM memberships WHERE user_id IN (1, 3) ORDER BY user_id");
        expect(roles).toEqual([
            { user_id: 1, role: 'resident', status: 'active' },
            { user_id: 3, role: 'manager', status: 'active' },
        ]);

        // New manager can log in and open /rooms
        await loginAs(page, 'resident');
        await expect(page.getByText('Your role: Manager')).toBeVisible();
        const newManagerRoomsRes = await page.goto('/rooms');
        expect(newManagerRoomsRes.status()).toBe(200);
        await expect(page.getByText('Transfer manager role')).toBeVisible();
        await logout(page);
    });
});
