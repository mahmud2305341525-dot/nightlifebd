import { test, expect } from '@playwright/test';
import { loginAsUser, monitorPage } from './helpers.mjs';

test.describe('Authenticated regular user safety tools, bookings & strict firewall', () => {
    test('user logs in, loads every user safety & planning route, and is blocked from vendor routes', async ({ page }) => {
        const mon = monitorPage(page);

        await loginAsUser(page, 'user@test.com', 'password');
        await expect(page).toHaveURL(/\/dashboard$/);
        await expect(page.locator('body')).toContainText('MRT Line 6');

        const userPages = [
            '/sos',
            '/timer',
            '/trips',
            '/contacts',
            '/reports/create',
            '/my-reports',
            '/planner',
            '/near-me',
            '/my-bookings',
            '/my-pickups',
            '/profile',
        ];

        for (const path of userPages) {
            const res = await page.goto(path);
            expect(res?.status(), `Unexpected status for ${path}`).toBeLessThan(400);
            await expect(page.locator('main')).toBeVisible();
        }

        // Strict Two-Way Firewall: regular user cannot access /vendor/* operational pages
        for (const forbiddenPath of ['/vendor/dashboard', '/vendor/counter-kit']) {
            const res = await page.goto(forbiddenPath);
            expect(res?.status(), `Expected 403 for ${forbiddenPath}`).toBe(403);
        }

        mon.assertNoErrors();
    });
});
