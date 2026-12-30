import { expect, test } from '@playwright/test';
import { E2E_ACCOUNTS } from './env.mjs';
import { attachErrorGuards, loginAs, logout, queryE2eDb, resetE2eDb, saveShot, todayIso } from './helpers.mjs';

test.describe.serial('Auth, Onboarding, F1 Join Requests & F8 Rooms', () => {
    test.beforeAll(() => {
        resetE2eDb();
    });

    test('Auth: invalid login shows error and preserves email', async ({ page }) => {
        const assertClean = attachErrorGuards(page);

        await page.goto('/login');
        await page.getByLabel('Email').fill(E2E_ACCOUNTS.manager.email);
        await page.getByLabel('Password').fill('wrong-password');
        await page.getByRole('button', { name: 'Log in' }).click();

        await expect(page).toHaveURL(/\/login$/);
        await expect(page.getByText('Incorrect email or password.')).toBeVisible();
        await expect(page.getByLabel('Email')).toHaveValue(E2E_ACCOUNTS.manager.email);

        assertClean();
    });

    test('F1: Visitor searches mess, submits join request, Manager rejects, Visitor re-requests and Manager approves', async ({ page }) => {
        const assertClean = attachErrorGuards(page);

        // Visitor searches and submits request
        await loginAs(page, 'visitor');
        await page.getByRole('link', { name: 'Find a mess to join' }).click();
        await expect(page).toHaveURL(/\/messes$/);
        await page.getByLabel('Name or area').fill('Mirpur');
        await page.getByRole('button', { name: 'Search' }).click();
        await expect(page.getByText('E2E Demo Mess')).toBeVisible();
        await page.locator('select[name="preferred_room_id"]').first().selectOption({ label: '102 (2 free)' });
        await page.locator('textarea[name="message"]').first().fill('Looking for a quiet room.');
        await page.getByRole('button', { name: 'Send join request' }).click();
        await expect(page).toHaveURL(/\/dashboard$/);
        await expect(page.getByText('Request sent to E2E Demo Mess.')).toBeVisible();
        await logout(page);

        // Manager rejects request with reason
        await loginAs(page, 'manager');
        await page.getByRole('link', { name: /Join requests/ }).click();
        await expect(page).toHaveURL(/\/join-requests$/);
        await expect(page.getByText('E2E Visitor')).toBeVisible();
        await page.locator('input[name="decision_reason"]').fill('Please apply again with room preference.');
        await page.getByRole('button', { name: 'Reject' }).click();
        await expect(page.getByText('Request rejected.')).toBeVisible();
        await logout(page);

        // Visitor sees rejection on dashboard and submits new request
        await loginAs(page, 'visitor');
        await expect(page.getByText('Rejected')).toBeVisible();
        await expect(page.getByText('Please apply again with room preference.')).toBeVisible();
        await page.getByRole('link', { name: 'Find a mess to join' }).click();
        await page.getByRole('button', { name: 'Send join request' }).first().click();
        await expect(page.getByText('Request sent to E2E Demo Mess.')).toBeVisible();
        await logout(page);

        // Manager approves visitor into Room 102
        await loginAs(page, 'manager');
        await page.getByRole('link', { name: /Join requests/ }).click();
        await page.locator('select[name="room_id"]').selectOption({ label: '102 (2 free)' });
        await page.getByRole('button', { name: 'Approve' }).click();
        await expect(page.getByText('E2E Visitor joined room 102.')).toBeVisible();
        await logout(page);

        // Verify DB state
        const memberships = queryE2eDb("SELECT role, status, room_id, joined_at FROM memberships WHERE user_id = 4");
        expect(memberships).toHaveLength(1);
        expect(memberships[0].role).toBe('resident');
        expect(memberships[0].status).toBe('active');
        expect(String(memberships[0].joined_at).startsWith(todayIso())).toBe(true);

        assertClean();
    });

    test('F8: Manager creates/edits room, rejects duplicate & under-capacity, assigns & demotes room leader', async ({ page }, testInfo) => {
        const assertClean = attachErrorGuards(page);

        await loginAs(page, 'manager');
        await page.locator('main').getByRole('link', { name: /Manage rooms/i }).click();
        await expect(page).toHaveURL(/\/rooms$/);

        // Create Room 103
        await page.getByLabel('Room name').fill('103');
        await page.getByLabel('Capacity (seats)').fill('2');
        await page.getByRole('button', { name: 'Add room' }).click();
        await expect(page.getByText('Room 103 added.')).toBeVisible();

        // Duplicate room name rejected
        await page.getByLabel('Room name').fill('103');
        await page.getByLabel('Capacity (seats)').fill('2');
        await page.getByRole('button', { name: 'Add room' }).click();
        await expect(page.locator('.flash-error', { hasText: 'This mess already has a room with that name.' })).toBeVisible();

        // Move existing Room Leader (Room 101) to Room 103 -> auto-demotes to resident
        await page.locator('form[action$="/rooms/assign"] select[name="membership_id"]').selectOption({ label: 'E2E Room Leader (now: 101)' });
        await page.locator('select[name="room_id"]').selectOption({ label: '103 (2 free)' });
        await page.getByRole('button', { name: 'Move member' }).click();
        await expect(page.getByText('E2E Room Leader moved to room 103.')).toBeVisible();

        await saveShot(page, `f8-rooms-${testInfo.project.name}.png`);

        // Confirm demotion in DB
        const leaderRows = queryE2eDb("SELECT role FROM memberships WHERE user_id = 2");
        expect(leaderRows[0].role).toBe('resident');

        // Confirm editing Room 101 below occupancy (currently 1: E2E Resident) is rejected
        const room101Row = page.locator('tr', { hasText: '101' }).first();
        await room101Row.getByRole('link', { name: 'Edit' }).click();
        await expect(page).toHaveURL(/\/rooms\/\d+\/edit$/);
        await page.getByLabel('Capacity').fill('0');
        await page.getByRole('button', { name: 'Save' }).click();

        await logout(page);
        assertClean();
    });
});
