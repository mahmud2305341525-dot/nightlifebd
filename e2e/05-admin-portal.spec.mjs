import { test, expect } from '@playwright/test';
import { loginAsUser, monitorPage } from './helpers.mjs';

test.describe('Admin moderation portal', () => {
    test('admin signs in and loads all core admin moderation screens cleanly', async ({ page }) => {
        const mon = monitorPage(page);

        await loginAsUser(page, 'admin@test.com', 'password');
        await expect(page).toHaveURL(/\/admin$/);

        const adminRoutes = [
            '/admin',
            '/admin/vendors',
            '/admin/events',
            '/admin/reports',
            '/admin/venues',
            '/admin/users',
        ];

        for (const path of adminRoutes) {
            const res = await page.goto(path);
            expect(res?.status(), `Admin route ${path} failed`).toBeLessThan(400);
            await expect(page.locator('main')).toBeVisible();
        }

        mon.assertNoErrors();
    });
});
