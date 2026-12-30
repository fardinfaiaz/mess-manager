import { expect, test } from '@playwright/test';
import { attachErrorGuards, loginAs, logout, queryE2eDb, resetE2eDb, saveShot, todayIso } from './helpers.mjs';

test.describe.serial('Community & Ops: F14, F20, F17, F15, F16, F19, F18', () => {
    test.beforeAll(() => {
        resetE2eDb();
    });

    test('F14: Manager publishes emergency alert, Resident sees dashboard banner & acknowledges, Manager resolves', async ({ page }) => {
        const assertClean = attachErrorGuards(page);

        await loginAs(page, 'manager');
        await page.goto('/alerts');
        await page.locator('#type').selectOption({ label: 'Water shortage' });
        await page.locator('#message').fill('Water supply interruption until 6 PM.');
        await page.getByRole('button', { name: 'Publish alert to all residents' }).click();
        await expect(page.getByText('Water supply interruption until 6 PM.')).toBeVisible();
        await logout(page);

        await loginAs(page, 'resident');
        await expect(page.getByText('Water supply interruption until 6 PM.')).toBeVisible();
        await page.getByRole('button', { name: 'I have seen this' }).click();
        await expect(page.getByRole('button', { name: 'I have seen this' })).toHaveCount(0);
        await logout(page);

        await loginAs(page, 'manager');
        await page.goto('/alerts');
        await page.getByRole('button', { name: 'Resolve' }).first().click();
        await expect(page.getByText(/resolved/i).first()).toBeVisible();
        await logout(page);

        assertClean();
    });

    test('F20: Manager publishes & pins notice, Resident sees it on dashboard', async ({ page }) => {
        const assertClean = attachErrorGuards(page);

        await loginAs(page, 'manager');
        await page.goto('/notices');
        await page.locator('input[name="title"]').fill('Monthly Meeting Friday');
        await page.locator('textarea[name="body"]').fill('All members please attend at 8 PM.');
        await page.getByRole('button', { name: 'Publish notice' }).click();
        await expect(page.getByText('Monthly Meeting Friday')).toBeVisible();
        await page.getByRole('button', { name: 'Pin' }).first().click();
        await logout(page);

        await loginAs(page, 'resident');
        await expect(page.getByText('Monthly Meeting Friday')).toBeVisible();
        await logout(page);

        assertClean();
    });

    test('F17: Resident submits complaint, Manager responds, Resident withdraws second complaint', async ({ page }) => {
        const assertClean = attachErrorGuards(page);

        await loginAs(page, 'resident');
        await page.goto('/complaints');
        await page.locator('#subject').fill('Corridor light flickering');
        await page.locator('#body').fill('The light outside Room 101 flickers constantly.');
        await page.getByRole('button', { name: 'Submit' }).click();
        await expect(page.getByText('Corridor light flickering')).toBeVisible();

        await page.locator('#subject').fill('Withdrawn draft complaint');
        await page.locator('#body').fill('Testing withdrawal flow cleanly.');
        await page.getByRole('button', { name: 'Submit' }).click();
        await page.locator('.card', { hasText: 'Withdrawn draft complaint' }).getByRole('button', { name: 'Withdraw' }).click();
        await expect(page.getByText(/withdrawn/i).first()).toBeVisible();
        await logout(page);

        await loginAs(page, 'manager');
        await page.goto('/complaints');
        const card = page.locator('.card', { hasText: 'Corridor light flickering' });
        await card.locator('textarea[name="response"]').fill('Electrician scheduled tomorrow.');
        await card.getByRole('button', { name: 'Save response' }).click();
        await expect(page.getByText('Electrician scheduled tomorrow.')).toBeVisible();
        await logout(page);

        assertClean();
    });

    test('F15 & F16: Shared item borrow/return and Facility booking/cancel', async ({ page }) => {
        const assertClean = attachErrorGuards(page);
        const today = todayIso();

        await loginAs(page, 'manager');
        await page.goto('/items');
        await page.locator('#name').fill('E2E Hammer');
        await page.getByRole('button', { name: 'Add item' }).click();
        await expect(page.getByText('E2E Hammer', { exact: true })).toBeVisible();

        await page.goto('/facilities');
        await page.locator('#name').fill('E2E Laundry');
        await page.locator('#open_time').fill('00:00');
        await page.locator('#close_time').fill('23:59');
        await page.getByRole('button', { name: 'Add facility' }).click();
        await expect(page.getByText('E2E Laundry', { exact: true })).toBeVisible();
        await logout(page);

        // Resident borrows item (leaves unreturned to test F18 block next)
        await loginAs(page, 'resident');
        await page.goto('/items');
        await page.locator('input[name="due_date"]').fill(today);
        await page.getByRole('button', { name: 'Borrow' }).click();
        await expect(page.getByText('Borrowed by E2E Resident')).toBeVisible();

        // Resident books & cancels a future facility slot (tomorrow)
        const tomorrow = new Date();
        tomorrow.setDate(tomorrow.getDate() + 1);
        const tIso = `${tomorrow.getFullYear()}-${String(tomorrow.getMonth() + 1).padStart(2, '0')}-${String(tomorrow.getDate()).padStart(2, '0')}`;
        await page.goto(`/facilities/1?date=${tIso}`);
        await page.getByRole('button', { name: 'Book' }).first().click();
        await expect(page.getByText(/booked/i).first()).toBeVisible();
        await page.getByRole('button', { name: 'Cancel' }).first().click();
        await expect(page.getByText(/cancelled/i).first()).toBeVisible();
        await logout(page);

        assertClean();
    });

    test('F19 -> F2: Repair ticket resolved with cost creates approved REPAIR expense', async ({ page }) => {
        const assertClean = attachErrorGuards(page);

        await loginAs(page, 'resident');
        await page.goto('/maintenance');
        await page.locator('#location').selectOption('room');
        await page.locator('#category').selectOption('electrical');
        await page.locator('#priority').selectOption('urgent');
        await page.locator('#description').fill('Ceiling fan stopped spinning in Room 101.');
        await page.getByRole('button', { name: 'Submit request' }).click();
        await expect(page.getByText(/Ceiling fan stopped spinning/i)).toBeVisible();
        await logout(page);

        await loginAs(page, 'manager');
        await page.goto('/maintenance');
        const ticket = queryE2eDb("SELECT id FROM repair_tickets ORDER BY id DESC LIMIT 1")[0];
        await page.goto(`/maintenance/${ticket.id}`);
        await page.locator('#status').selectOption('in_progress');
        await page.locator('#assignee').fill('Karim Electrician');
        await page.getByRole('button', { name: 'Save update' }).click();
        await expect(page.locator('.badge-in_progress')).toBeVisible();

        await page.locator('#status').selectOption('resolved');
        await page.locator('#cost').fill('400.00');
        await page.getByRole('button', { name: 'Save update' }).click();
        await expect(page.locator('.badge-resolved')).toBeVisible();

        // Confirm F2 REPAIR expense auto-created as approved
        await page.goto('/expenses');
        await expect(page.locator('tr', { hasText: 'REPAIR' })).toContainText('400.00');
        await expect(page.locator('tr', { hasText: 'REPAIR' })).toContainText(/approved/i);
        await logout(page);

        assertClean();
    });

    test('F18: Move-out blocked by unreturned F15 item, then cleared, settled, completed & readable post-leave', async ({ page }, testInfo) => {
        const assertClean = attachErrorGuards(page);
        const today = todayIso();

        await loginAs(page, 'resident');
        await page.goto('/move-outs');
        await page.locator('#planned_date').fill(today);
        await page.locator('#reason').fill('Graduating this semester');
        await page.getByRole('button', { name: 'Send request' }).click();
        await expect(page.getByText('1 left')).toBeVisible();
        const moveOutUrl = page.url();
        await logout(page);

        // Manager settles (refund 500.00) and cannot complete yet due to unreturned F15 item
        await loginAs(page, 'manager');
        await page.goto(moveOutUrl);
        await page.locator('#deposit').fill('1000');
        await page.locator('#reimbursement').fill('0');
        await page.locator('#dues').fill('500');
        await page.getByRole('button', { name: 'Save settlement' }).click();
        await expect(page.getByText('Refund to resident')).toBeVisible();
        await expect(page.getByText('Not possible yet.')).toBeVisible();
        await logout(page);

        // Resident returns the F15 item -> checklist clears
        await loginAs(page, 'resident');
        await page.goto('/items');
        await page.getByRole('button', { name: 'Mark as returned' }).click();
        await expect(page.getByText(/returned/i).first()).toBeVisible();
        await logout(page);

        // Manager completes move-out
        await loginAs(page, 'manager');
        await page.goto(moveOutUrl);
        await expect(page.getByText('Clear').first()).toBeVisible();
        await page.locator('#payment_settled').check();
        await page.getByRole('button', { name: 'Complete move-out' }).click();
        await expect(page.getByText(/has moved out and the seat is free/i)).toBeVisible();
        await saveShot(page, `f18-moveout-complete-${testInfo.project.name}.png`);
        await logout(page);

        // Former resident can still read their final settlement from dashboard
        await loginAs(page, 'resident');
        await expect(page.getByRole('link', { name: /My final settlement/i })).toBeVisible();
        await page.getByRole('link', { name: /My final settlement/i }).click();
        await expect(page.getByRole('columnheader', { name: 'Refund paid' })).toBeVisible();
        await expect(page.getByRole('columnheader', { name: '500.00 BDT' })).toBeVisible();
        await logout(page);

        assertClean();
    });
});
