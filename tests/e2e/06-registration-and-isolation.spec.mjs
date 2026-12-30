import { execFileSync } from 'node:child_process';
import { expect, test } from '@playwright/test';
import { E2E_DB_PATH, REPO_ROOT } from './env.mjs';
import { attachErrorGuards, loginAs, logout, queryE2eDb, resetE2eDb } from './helpers.mjs';

function seedE2eSystemAdmin() {
    const php = `
        require 'vendor/autoload.php';
        $app = require 'bootstrap/app.php';
        $app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();
        $admin = new App\\Models\\User([
            'name' => 'E2E System Admin',
            'email' => 'sysadmin@e2e.local',
            'password' => Illuminate\\Support\\Facades\\Hash::make('E2eAdminPass!2026'),
        ]);
        $admin->is_system_admin = true;
        $admin->save();
    `;
    execFileSync('php', ['-r', php], {
        cwd: REPO_ROOT,
        env: {
            ...process.env,
            DB_CONNECTION: 'sqlite',
            DB_DATABASE: E2E_DB_PATH,
        },
        stdio: 'pipe',
    });
}

test.describe.serial('Registration, System Admin mess provisioning & cross-mess isolation', () => {
    test.beforeAll(() => {
        resetE2eDb();
        seedE2eSystemAdmin();
    });

    test('Registration: duplicate email rejected, valid registration lands on dashboard without mess creation', async ({ page }) => {
        const assertClean = attachErrorGuards(page);

        await page.goto('/register');
        await page.locator('#name').fill('Dup User');
        await page.locator('#email').fill('manager@e2e.local');
        await page.locator('#password').fill('E2eTestPass!2026');
        await page.locator('#password_confirmation').fill('E2eTestPass!2026');
        await page.getByRole('button', { name: 'Register' }).click();
        await expect(page).toHaveURL(/\/register$/);
        expect(queryE2eDb("SELECT COUNT(*) AS c FROM users WHERE email = 'manager@e2e.local'")[0].c).toBe(1);

        await page.locator('#name').fill('Manager B');
        await page.locator('#email').fill('managerb@e2e.local');
        await page.locator('#password').fill('E2eTestPass!2026');
        await page.locator('#password_confirmation').fill('E2eTestPass!2026');
        await page.getByRole('button', { name: 'Register' }).click();
        await expect(page).toHaveURL(/\/dashboard$/);
        await expect(page.getByText('You are not part of a mess yet.')).toBeVisible();
        await expect(page.getByRole('link', { name: 'Create a new mess' })).toHaveCount(0);
        await logout(page);

        assertClean();
    });

    test('System Admin creates Mess B and assigns Manager B; ordinary user gets 403 on admin routes', async ({ page }) => {
        // Verify ordinary user cannot access /admin or /messes/create
        await loginAs(page, { email: 'managerb@e2e.local', password: 'E2eTestPass!2026' });
        expect((await page.goto('/admin')).status(), 'non-admin /admin').toBe(403);
        expect((await page.goto('/messes/create')).status(), 'non-admin /messes/create').toBe(403);
        await logout(page);

        const assertClean = attachErrorGuards(page);

        // Log in as Global System Admin
        await page.goto('/login');
        await page.getByLabel('Email').fill('sysadmin@e2e.local');
        await page.getByLabel('Password').fill('E2eAdminPass!2026');
        await page.getByRole('button', { name: 'Log in' }).click();
        await expect(page).toHaveURL(/\/admin$/);
        await expect(page.getByRole('heading', { name: 'System Admin Dashboard' })).toBeVisible();

        const managerBRow = queryE2eDb("SELECT id FROM users WHERE email = 'managerb@e2e.local'");
        await page.locator('#mess_name').fill('Mess B');
        await page.locator('#mess_address').fill('2 Other Road');
        await page.locator('#mess_area').fill('Uttara');
        await page.locator('#manager_user_id').selectOption(String(managerBRow[0].id));
        await page.getByRole('button', { name: 'Create Mess & Assign Manager' }).click();
        await expect(page.getByText('Mess "Mess B" created and assigned to Manager B as Manager.')).toBeVisible();

        const rows = queryE2eDb("SELECT m.role, m.status FROM memberships m JOIN users u ON u.id = m.user_id WHERE u.email = 'managerb@e2e.local'");
        expect(rows).toEqual([{ role: 'manager', status: 'active' }]);
        await logout(page);

        assertClean();
    });

    test('Cross-mess isolation: Mess B manager cannot reach Mess A records', async ({ page }) => {
        await loginAs(page, { email: 'managerb@e2e.local', password: 'E2eTestPass!2026' });

        // Mess A room and billing period belong to another mess
        const roomRes = await page.goto('/rooms/1/edit');
        expect(roomRes.status(), 'foreign room edit').toBe(404);
        expect((await page.goto('/expenses?period_id=1')).status(), 'foreign expense period').toBe(403);
        expect((await page.goto('/meal-rate?period_id=1')).status(), 'foreign meal-rate period').toBe(403);

        // Statements silently fall back (documented PQ-09) but must never leak Mess A data
        const stRes = await page.goto('/statements?billing_period_id=1');
        expect(stRes.status()).toBe(200);
        await expect(page.getByText('E2E Resident')).toHaveCount(0);
        await expect(page.getByText('E2E Demo Mess')).toHaveCount(0);

        // Mess B's own pages show none of Mess A's members
        await page.goto('/rooms');
        await expect(page.getByText('E2E Resident')).toHaveCount(0);
        await page.goto('/dashboard');
        await logout(page);
    });
});
