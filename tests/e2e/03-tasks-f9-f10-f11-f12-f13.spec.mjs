import { expect, test } from '@playwright/test';
import { attachErrorGuards, loginAs, logout, queryE2eDb, resetE2eDb, saveShot, todayIso } from './helpers.mjs';

test.describe.serial('Tasks & Governance: F9 -> F10 -> F11 -> F12 -> F13', () => {
    test.beforeAll(() => {
        resetE2eDb();
    });

    test('F9: task types reject case-insensitive duplicate, Manager & Room Leader assign tasks', async ({ page }) => {
        const assertClean = attachErrorGuards(page);
        const today = todayIso();

        await loginAs(page, 'manager');
        await page.goto('/task-types');
        await page.locator('#new_name').fill('Clean Kitchen');
        await page.getByRole('button', { name: 'Add task type' }).click();
        await expect(page.getByText(/added/i)).toBeVisible();

        // Case-insensitive duplicate rejected (BUG-008)
        await page.locator('#new_name').fill('clean kitchen');
        await page.getByRole('button', { name: 'Add task type' }).click();
        await expect(page.locator('.flash-error', { hasText: /already has a task type with that name/i })).toBeVisible();

        // Assign task to E2E Resident (membership_id=3) and another to E2E Room Leader (membership_id=2)
        await page.goto('/tasks');
        await page.locator('#task_type_id').selectOption({ label: 'Clean Kitchen' });
        await page.locator('#membership_id').selectOption('3');
        await page.locator('#due_date').fill(today);
        await page.getByRole('button', { name: 'Assign task' }).click();
        await expect(page.getByText(/assigned/i)).toBeVisible();

        await page.locator('#task_type_id').selectOption({ label: 'Clean Kitchen' });
        await page.locator('#membership_id').selectOption('2');
        await page.locator('#due_date').fill(today);
        await page.getByRole('button', { name: 'Assign task' }).click();
        await expect(page.getByText(/assigned/i)).toBeVisible();

        await logout(page);
        assertClean();
    });

    test('F10: Resident proposes duty exchange, Room Leader accepts, Manager approves swap', async ({ page }) => {
        const assertClean = attachErrorGuards(page);

        const residentTask = queryE2eDb('SELECT id FROM task_assignments WHERE membership_id = 3 ORDER BY id LIMIT 1')[0];
        const leaderTask = queryE2eDb('SELECT id FROM task_assignments WHERE membership_id = 2 ORDER BY id LIMIT 1')[0];

        await loginAs(page, 'resident');
        await page.goto('/duty-trades');
        await page.locator('#offered_task_assignment_id').selectOption(String(residentTask.id));
        await page.locator('#requested_task_assignment_id').selectOption(String(leaderTask.id));
        await page.locator('#reason').fill('Exam conflict');
        await page.getByRole('button', { name: 'Request duty exchange' }).click();
        await expect(page.locator('.flash-success')).toBeVisible();
        expect(queryE2eDb('SELECT status FROM duty_trade_requests')[0].status).toBe('pending_acceptance');
        await logout(page);

        await loginAs(page, 'leader');
        await page.goto('/duty-trades');
        // The accept form is guarded by a browser confirm() dialog; Playwright dismisses dialogs by default.
        page.once('dialog', (d) => d.accept());
        await page.getByRole('button', { name: 'Accept exchange' }).click();
        await expect(page.locator('.flash-success')).toContainText('Exchange accepted');
        expect(queryE2eDb('SELECT status FROM duty_trade_requests')[0].status).toBe('pending_approval');
        await logout(page);

        await loginAs(page, 'manager');
        await page.goto('/duty-trades');
        page.once('dialog', (d) => d.accept());
        await page.getByRole('button', { name: 'Approve & swap' }).click();
        await expect(page.locator('.flash-success')).toBeVisible();
        // Assignees actually swapped
        expect(queryE2eDb(`SELECT membership_id FROM task_assignments WHERE id = ${residentTask.id}`)[0].membership_id).toBe(2);
        expect(queryE2eDb(`SELECT membership_id FROM task_assignments WHERE id = ${leaderTask.id}`)[0].membership_id).toBe(3);
        await logout(page);

        assertClean();
    });

    test('F11: Manager creates rotation, views projection, generates cycle, pauses and resumes', async ({ page }) => {
        const assertClean = attachErrorGuards(page);
        const today = todayIso();

        await loginAs(page, 'manager');
        await page.goto('/duty-rotations');
        await page.locator('#create_task_type_id').selectOption({ label: 'Clean Kitchen' });
        await page.locator('#create_frequency').selectOption('weekly');
        await page.locator('#create_start_date').fill(today);
        await page.locator('input[name="participant_ids[]"]').first().check();
        await page.locator('input[name="participant_ids[]"]').nth(1).check();
        await page.getByRole('button', { name: 'Create rotation' }).click();
        await expect(page.getByText(/Projected upcoming duties/i)).toBeVisible();

        // Generate next duty cycle
        const beforeTasks = queryE2eDb('SELECT COUNT(*) AS c FROM task_assignments')[0].c;
        page.once('dialog', (d) => d.accept());
        await page.getByRole('button', { name: /Generate next duty/i }).click();
        await expect(page.locator('.flash-success')).toContainText('Generated');
        expect(queryE2eDb('SELECT COUNT(*) AS c FROM task_assignments')[0].c).toBe(beforeTasks + 1);

        // Pause and resume
        await page.getByRole('button', { name: 'Pause rotation' }).click();
        await expect(page.locator('.f11-badge-paused')).toBeVisible();
        await page.getByRole('button', { name: 'Resume rotation' }).click();
        await expect(page.getByText('Active').first()).toBeVisible();

        await logout(page);
        assertClean();
    });

    test('F12: create house rule, record violation, apply fine, post via F4, reverse creating FINE_REVERSAL credit', async ({ page }, testInfo) => {
        const assertClean = attachErrorGuards(page);
        const today = todayIso();

        await loginAs(page, 'manager');
        await page.goto('/house-rules');
        await page.locator('#new_title').fill('Late Noise');
        await page.locator('#new_default_fine').fill('100.00');
        await page.getByRole('button', { name: 'Add house rule' }).click();
        await expect(page.locator('.flash-success')).toContainText('added');

        await page.goto('/violations');
        const rule = queryE2eDb("SELECT id FROM house_rules WHERE title = 'Late Noise' LIMIT 1")[0];
        await page.locator('#membership_id').selectOption('3');
        await page.locator('#house_rule_id').selectOption(String(rule.id));
        await page.locator('#date').fill(today);
        await page.locator('#note').fill('Loud music at 1am');
        await page.getByRole('button', { name: 'Record violation' }).click();
        await expect(page.locator('.flash-success')).toContainText('violation recorded');

        page.once('dialog', (d) => d.accept());
        await page.getByRole('button', { name: /Apply fine/i }).click();
        await expect(page.locator('.flash-success')).toContainText('applied');

        // Post fine via F4
        await page.goto('/statements');
        await page.getByRole('button', { name: /Post Pending Charges/i }).click();
        await expect(page.getByText(/Posted 0 expense share\(s\) and 1 violation fine\(s\)/i)).toBeVisible();

        // Reverse posted fine via F12
        await page.goto('/violations');
        await page.locator('input[name="reversal_reason"]').fill('First offense waived');
        page.once('dialog', (d) => d.accept());
        await page.getByRole('button', { name: 'Reverse violation' }).click();
        await expect(page.locator('.flash-success')).toContainText('Violation reversed');

        // Verify ledger kept original FINE and added FINE_REVERSAL
        expect(queryE2eDb("SELECT COUNT(*) AS c FROM ledger_entries WHERE type = 'FINE'")[0].c).toBe(1);
        expect(queryE2eDb("SELECT COUNT(*) AS c FROM ledger_entries WHERE type = 'FINE_REVERSAL'")[0].c).toBe(1);

        // Verify F4 displays Fine Reversal Credits (F12)
        await page.goto('/statements?membership_id=3');
        await expect(page.getByRole('cell', { name: 'Fine Reversal Credits (F12)' })).toBeVisible();
        await saveShot(page, `f12-violations-${testInfo.project.name}.png`);

        await logout(page);
        assertClean();
    });

    test('F13: 3 strikes trigger Limit reached, toggle strike updates count, decoupled from F12', async ({ page }) => {
        const assertClean = attachErrorGuards(page);
        const today = todayIso();

        await loginAs(page, 'manager');
        await page.goto('/warnings');

        for (let i = 1; i <= 3; i++) {
            await page.locator('#membership_id').selectOption({ label: 'E2E Resident' });
            await page.locator('#reason').fill(`E2E Strike Warning #${i}`);
            await page.locator('#date').fill(today);
            await page.getByRole('button', { name: 'Record warning' }).click();
            await expect(page.getByText(/recorded|saved|added/i).first()).toBeVisible();
        }
        await expect(page.getByText('Limit reached')).toBeVisible();
        await logout(page);

        // Resident sees 3 of 3 strikes on dashboard
        await loginAs(page, 'resident');
        await expect(page.getByText('3 of 3')).toBeVisible();
        await logout(page);

        // Manager verifies history and toggles 1 strike off
        await loginAs(page, 'manager');
        await page.goto('/warnings');
        await page.locator('tr', { hasText: 'E2E Resident' }).getByRole('link', { name: 'History' }).click();
        await page.getByRole('button', { name: /Remove strike|Don't count/i }).first().click();
        await logout(page);

        await loginAs(page, 'resident');
        await expect(page.getByText('2 of 3')).toBeVisible();
        await logout(page);

        // F12 violations count unaffected by F13 warnings
        expect(queryE2eDb('SELECT COUNT(*) AS c FROM warnings')[0].c).toBe(3);
        expect(queryE2eDb('SELECT COUNT(*) AS c FROM violations')[0].c).toBe(1);

        assertClean();
    });
});
