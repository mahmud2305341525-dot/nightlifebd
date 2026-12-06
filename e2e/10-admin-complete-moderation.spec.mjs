import { test, expect } from '@playwright/test';
import { loginAsUser, monitorPage } from './helpers.mjs';

test.describe('Admin complete moderation coverage', () => {
    test('admin loads every single moderation, safety, audit & user route cleanly', async ({ page }) => {
        const mon = monitorPage(page);

        await loginAsUser(page, 'admin@test.com', 'password');
        await expect(page).toHaveURL(/\/admin$/);

        const adminRoutes = [
            '/admin',
            '/admin/vendors',
            '/admin/events',
            '/admin/events/create',
            '/admin/events/scanner',
            '/admin/reports',
            '/admin/flags',
            '/admin/appeals',
            '/admin/takedowns',
            '/admin/venues',
            '/admin/venue-claims',
            '/admin/owners',
            '/admin/safe-havens',
            '/admin/evidence-assistant',
            '/admin/audit-logs',
            '/admin/users',
        ];

        for (const path of adminRoutes) {
            const res = await page.goto(path);
            expect(res?.status(), `Admin route ${path} returned >= 400`).toBeLessThan(400);
            await expect(page.locator('main')).toBeVisible();
        }

        mon.assertNoErrors();
    });
});
