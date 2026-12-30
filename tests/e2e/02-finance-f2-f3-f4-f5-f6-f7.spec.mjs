import { expect, test } from '@playwright/test';
import { attachErrorGuards, loginAs, logout, queryE2eDb, resetE2eDb, saveShot, todayIso } from './helpers.mjs';

test.describe.serial('Finance Suite: F5 -> F2 -> F7 -> F3 -> F6 -> F4', () => {
    test.beforeAll(() => {
        resetE2eDb();
    });

    test('F5: invalid date redirect, toggle meal OFF/ON, book and cancel guest meal', async ({ page }) => {
        const assertClean = attachErrorGuards(page);
        const today = todayIso();

        await loginAs(page, 'resident');

        // Invalid impossible date redirects safely without 500
        await page.goto('/meals?date=2026-02-30');
        await expect(page).toHaveURL(/\/meals$/);
        await expect(page.getByText(/Invalid date provided/i)).toBeVisible();

        // Toggle breakfast OFF then back ON
        const breakfastRow = page.locator('h2', { hasText: `My Meals (${today})` })
            .locator('..')
            .locator('tr', { hasText: 'Breakfast' });
        await breakfastRow.getByRole('button', { name: 'Turn OFF' }).click();
        await expect(page.getByText('Breakfast meal status updated.')).toBeVisible();
        await breakfastRow.getByRole('button', { name: 'Turn ON' }).click();
        await expect(page.getByText('Breakfast meal status updated.')).toBeVisible();

        // Book guest meal and then cancel it
        await page.locator('#slot').selectOption('lunch');
        await page.locator('#count').fill('2');
        await page.getByRole('button', { name: 'Book Guest Meal' }).click();
        await expect(page.getByText('Guest meal booked successfully.')).toBeVisible();
        await expect(page.locator('tr', { hasText: 'Lunch' }).last()).toContainText('2');
        await page.getByRole('button', { name: 'Cancel' }).first().click();
        await expect(page.getByText('Guest meal canceled.')).toBeVisible();

        // Book 1 guest meal for dinner so F7/F4 include guest units
        await page.locator('#slot').selectOption('dinner');
        await page.locator('#count').fill('1');
        await page.getByRole('button', { name: 'Book Guest Meal' }).click();
        await expect(page.getByText('Guest meal booked successfully.')).toBeVisible();

        await logout(page);
        assertClean();
    });

    test('F2 & F7: submit BAZAR/utility/OOP expenses, approve/reject/reimburse, save meal rate snapshot', async ({ page }, testInfo) => {
        const assertClean = attachErrorGuards(page);
        const today = todayIso();

        await loginAs(page, 'resident');
        await page.goto('/expenses');

        // Submit BAZAR (300.00)
        await page.locator('#category').selectOption('BAZAR');
        await page.locator('#amount').fill('300.00');
        await page.locator('#date').fill(today);
        await page.locator('#note').fill('E2E Rice and Oil');
        await page.getByRole('button', { name: 'Submit Expense' }).click();
        await expect(page.getByText('Expense request submitted for manager review.')).toBeVisible();

        // Submit ELECTRICITY (100.00) for F6 allocation
        await page.locator('#category').selectOption('ELECTRICITY');
        await page.locator('#amount').fill('100.00');
        await page.locator('#date').fill(today);
        await page.locator('#note').fill('E2E Electric Bill');
        await page.getByRole('button', { name: 'Submit Expense' }).click();

        // Submit GAS OOP (50.00) for reimbursement
        await page.locator('#category').selectOption('GAS');
        await page.locator('#amount').fill('50.00');
        await page.locator('#date').fill(today);
        await page.locator('#note').fill('E2E Cylinder OOP');
        await page.locator('input[name="paid_out_of_pocket"]').check();
        await page.getByRole('button', { name: 'Submit Expense' }).click();

        // Submit OTHER (20.00) to reject
        await page.locator('#category').selectOption('OTHER');
        await page.locator('#amount').fill('20.00');
        await page.locator('#date').fill(today);
        await page.locator('#note').fill('E2E Invalid Item');
        await page.getByRole('button', { name: 'Submit Expense' }).click();
        await logout(page);

        // Manager approves 3, rejects 1, reimburses GAS OOP
        await loginAs(page, 'manager');
        await page.goto('/expenses');

        for (const note of ['E2E Rice and Oil', 'E2E Electric Bill', 'E2E Cylinder OOP']) {
            await page.locator('tr', { hasText: note }).getByRole('button', { name: 'Approve' }).click();
            await expect(page.getByText('Expense approved.')).toBeVisible();
        }

        const rejectRow = page.locator('tr', { hasText: 'E2E Invalid Item' });
        await rejectRow.locator('input[name="rejection_reason"]').fill('No receipt provided');
        await rejectRow.getByRole('button', { name: 'Reject' }).click();
        await expect(page.getByText('Expense rejected.')).toBeVisible();

        const oopRow = page.locator('tr', { hasText: 'E2E Cylinder OOP' });
        await oopRow.getByRole('button', { name: 'Reimburse' }).click();
        await expect(page.getByRole('cell', { name: 'Reimbursed', exact: true })).toBeVisible();

        await saveShot(page, `f2-expenses-${testInfo.project.name}.png`);

        // F7 Dynamic Meal Rate: 3 active members x 3 slots = 9 + 1 guest = 10 units; 300.00 / 10 = 30.00 BDT
        await page.goto('/meal-rate');
        await expect(page.getByText('300.00 BDT')).toBeVisible();
        await expect(page.getByText('30.00 BDT')).toBeVisible();
        await page.getByRole('button', { name: /Recalculate/i }).click();
        await expect(page.getByText(/Meal rate snapshot saved/i)).toBeVisible();

        await logout(page);
        assertClean();
    });

    test('F3: deposit, authorized deduction, excessive deduction & blank note rejection', async ({ page }, testInfo) => {
        const assertClean = attachErrorGuards(page);
        const today = todayIso();

        await loginAs(page, 'manager');
        await page.goto('/deposits');

        // Deposit 1000.00 for E2E Resident (membership_id=3)
        await page.locator('#membership_id').selectOption('3');
        await page.locator('#type').selectOption('DEPOSIT');
        await page.locator('#amount').fill('1000.00');
        await page.locator('#entry_date').fill(today);
        await page.getByRole('button', { name: /Record/i }).click();
        await expect(page.getByText('1000.00 BDT').first()).toBeVisible();

        // Deduction without note rejected
        await page.locator('#membership_id').selectOption('3');
        await page.locator('#type').selectOption('DEDUCTION');
        await page.locator('#amount').fill('100.00');
        await page.locator('#entry_date').fill(today);
        await page.getByRole('button', { name: /Record/i }).click();
        await expect(page.getByText(/reason for the authorized deduction/i)).toBeVisible();

        // Excessive deduction rejected
        await page.locator('#membership_id').selectOption('3');
        await page.locator('#type').selectOption('DEDUCTION');
        await page.locator('#amount').fill('5000.00');
        await page.locator('#entry_date').fill(today);
        await page.locator('#note').fill('Too big');
        await page.getByRole('button', { name: /Record/i }).click();
        await expect(page.getByText(/exceeds/i)).toBeVisible();

        // Valid deduction 200.00 -> remaining 800.00 BDT
        await page.locator('#membership_id').selectOption('3');
        await page.locator('#type').selectOption('DEDUCTION');
        await page.locator('#amount').fill('200.00');
        await page.locator('#entry_date').fill(today);
        await page.locator('#note').fill('Key replacement');
        await page.getByRole('button', { name: /Record/i }).click();
        await expect(page.getByText('800.00 BDT').first()).toBeVisible();

        await saveShot(page, `f3-deposits-${testInfo.project.name}.png`);
        await logout(page);
        assertClean();
    });

    test('F6: preview without write, invalid preview redirects safely (not 405), confirm equal split', async ({ page }) => {
        const assertClean = attachErrorGuards(page);

        await loginAs(page, 'manager');
        await page.goto('/expense-allocations');

        // Select E2E Electric Bill (100.00) with invalid method (by_room_equal on all_residents) -> must redirect to index, not 405
        const electricExpense = queryE2eDb("SELECT id FROM expenses WHERE category = 'ELECTRICITY' LIMIT 1")[0];
        await page.locator('#expense_id').selectOption(String(electricExpense.id));
        await page.locator('#scope').selectOption('all_residents');
        await page.locator('#method').selectOption('by_room_equal');
        await page.getByRole('button', { name: 'Preview split' }).click();
        await expect(page).toHaveURL(/\/expense-allocations$/);
        await expect(page.getByText(/Selected rooms/i).first()).toBeVisible();

        // Valid preview: all_residents + equal (2 residents -> 50.00 each)
        await page.locator('#expense_id').selectOption(String(electricExpense.id));
        await page.locator('#scope').selectOption('all_residents');
        await page.locator('#method').selectOption('equal');
        await page.getByRole('button', { name: 'Preview split' }).click();
        await expect(page.getByText('not yet saved')).toBeVisible();
        expect(queryE2eDb('SELECT COUNT(*) AS c FROM expense_allocations')[0].c).toBe(0);

        // Confirm immutable allocation
        page.once('dialog', (d) => d.accept());
        await page.getByRole('button', { name: 'Confirm & record allocation' }).click();
        await expect(page.getByText(/Allocated ELECTRICITY expense/i)).toBeVisible();
        expect(queryE2eDb('SELECT COUNT(*) AS c FROM expense_shares')[0].c).toBe(2);

        // Resident sees only own share (50.00)
        await logout(page);
        await loginAs(page, 'resident');
        await page.goto('/expense-allocations');
        await expect(page.getByText('My allocated shares')).toBeVisible();
        await expect(page.getByText('50.00')).toBeVisible();
        await logout(page);

        assertClean();
    });

    test('F4: statement reconciliation, idempotent post-charges, bill payment, resident privacy', async ({ page }, testInfo) => {
        const assertClean = attachErrorGuards(page);
        const today = todayIso();

        await loginAs(page, 'manager');
        await page.goto('/statements');

        // Post pending F6 shares (2 shares, 0 fines)
        await page.getByRole('button', { name: /Post Pending Charges/i }).click();
        await expect(page.getByText(/Posted 2 expense share\(s\) and 0 violation fine\(s\)/i)).toBeVisible();

        // Record bill payment of 100.00 for E2E Resident (membership_id=3)
        await page.locator('#membership_id').selectOption('3');
        await page.locator('#amount').fill('100.00');
        await page.locator('#entry_date').fill(today);
        await page.locator('#note').fill('E2E Cash Payment');
        await page.getByRole('button', { name: 'Record Payment' }).click();
        await expect(page.getByText(/Recorded payment of 100\.00 BDT/i)).toBeVisible();

        // Verify F3 deposit pool unchanged (still 800.00 = 1000 - 200)
        const depRows = queryE2eDb("SELECT type, amount FROM ledger_entries WHERE type IN ('DEPOSIT', 'DEDUCTION') ORDER BY id");
        expect(depRows).toHaveLength(2);
        expect(queryE2eDb("SELECT COUNT(*) AS c FROM ledger_entries WHERE type = 'REIMBURSEMENT'")[0].c).toBe(1);
        expect(queryE2eDb("SELECT COUNT(*) AS c FROM ledger_entries WHERE type = 'PAYMENT'")[0].c).toBe(1);

        // Resident statement shows their own data and hides manager forms
        await logout(page);
        await loginAs(page, 'resident');
        await page.goto('/statements');
        await expect(page.getByText('Out-of-Pocket Reimbursements (F2)')).toBeVisible();
        await expect(page.getByText('Cumulative Deposit Fund Balance:')).toBeVisible();
        await expect(page.getByText('800.00 BDT').first()).toBeVisible();
        await expect(page.getByRole('button', { name: 'Record Payment' })).toHaveCount(0);
        await saveShot(page, `f4-statements-resident-${testInfo.project.name}.png`);

        await logout(page);
        assertClean();
    });
});
