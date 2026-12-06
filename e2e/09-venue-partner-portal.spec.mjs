import { test, expect } from '@playwright/test';
import { loginAsUser, monitorPage } from './helpers.mjs';

test.describe('Venue Partner portal & strict role isolation', () => {
    test('partner accesses dashboard, venues CRUD, events submission, right-of-reply & stays isolated', async ({ page }) => {
        const mon = monitorPage(page);

        await loginAsUser(page, 'partner@test.com', 'password');
        await expect(page).toHaveURL(/\/partner\/dashboard$/);

        for (const path of [
            '/partner/dashboard',
            '/partner/venues',
            '/partner/venues/create',
            '/partner/events/submit',
            '/partner/responses',
        ]) {
            const res = await page.goto(path);
            expect(res?.status(), `Unexpected status for ${path}`).toBeLessThan(400);
            await expect(page.locator('main')).toBeVisible();
        }

        // Open first owned venue edit page and perform non-destructive update
        await page.goto('/partner/venues');
        const firstEdit = page.locator('a[href*="/partner/venues/"][href$="/edit"]').first();
        await expect(firstEdit).toBeVisible();
        await Promise.all([page.waitForURL(/\/partner\/venues\/\d+\/edit/), firstEdit.click()]);
        await expect(page.locator('input[name="name"]')).toBeVisible();
        await Promise.all([
            page.waitForLoadState('domcontentloaded'),
            page.locator('form[action*="/partner/venues/"] button:has-text("Save changes")').click(),
        ]);

        // Strict isolation: partner cannot open Street Vendor Portal or Admin Portal
        for (const forbidden of ['/vendor/dashboard', '/admin']) {
            const res = await page.goto(forbidden);
            expect(res?.status(), `Expected 403 for ${forbidden}`).toBe(403);
        }

        mon.assertNoErrors();
    });
});
