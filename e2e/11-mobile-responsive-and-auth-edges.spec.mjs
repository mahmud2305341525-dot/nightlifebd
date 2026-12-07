import { test, expect } from '@playwright/test';
import { loginAsUser, loginAsVendor, monitorPage } from './helpers.mjs';

test.describe('Mobile 390x844 responsive layout & authentication security edges', () => {
    test('mobile viewport renders cleanly with no broken horizontal overflow', async ({ browser }) => {
        const mobileCtx = await browser.newContext({ viewport: { width: 390, height: 844 } });
        const page = await mobileCtx.newPage();
        const mon = monitorPage(page);

        try {
            for (const publicPath of ['/', '/heatmap', '/route', '/events', '/vendors']) {
                await page.goto(publicPath);
                await expect(page.locator('body')).toBeVisible();
                const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
                expect(overflow, `Horizontal overflow on mobile ${publicPath}: ${overflow}px`).toBeLessThanOrEqual(12);
            }

            await loginAsUser(page, 'user@test.com', 'password');
            await page.goto('/dashboard');
            await expect(page.locator('nav[aria-label="Mobile navigation"]')).toBeVisible();
            const dashOverflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
            expect(dashOverflow).toBeLessThanOrEqual(12);

            await page.request.post('/logout', {
                form: { _token: await page.locator('meta[name="csrf-token"]').getAttribute('content') },
            });

            await loginAsVendor(page, 'vendor@nightlifebd.test', 'Vendor@2026!');
            await page.goto('/vendor/orders');
            const vendorOverflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
            expect(vendorOverflow).toBeLessThanOrEqual(12);

            mon.assertNoErrors();
        } finally {
            await mobileCtx.close();
        }
    });

    test('auth edge cases: forgot-password, live strength meter, bad password error & cross-portal routing', async ({ page }) => {
        const mon = monitorPage(page);

        // Forgot password screen
        await page.goto('/forgot-password');
        await expect(page.locator('input[name="email"]')).toBeVisible();

        // Register password-strength meter responds to typing
        await page.goto('/register');
        await page.fill('#password', 'abc');
        await expect(page.locator('body')).toContainText(/Weak| দুর্বল/i);
        await page.fill('#password', 'NightLife@2026!');
        await expect(page.locator('body')).toContainText(/Strong|শক্তিশালী/i);

        // Invalid login credentials show clean validation feedback
        await page.goto('/login');
        await page.fill('input[name="email"]', 'user@test.com');
        await page.fill('input[name="password"]', 'WrongPassword#999');
        await Promise.all([
            page.waitForLoadState('domcontentloaded'),
            page.click('button[type="submit"]'),
        ]);
        await expect(page).toHaveURL(/\/login$/);
        await expect(page.locator('body')).toContainText(/do not match|credentials/i);

        // Regular user rejected cleanly at /vendor/login
        await page.goto('/vendor/login');
        await page.fill('input[name="email"]', 'user@test.com');
        await page.fill('input[name="password"]', 'password');
        await Promise.all([
            page.waitForLoadState('domcontentloaded'),
            page.click('button[type="submit"]'),
        ]);
        await expect(page).toHaveURL(/\/vendor\/login$/);
        await expect(page.locator('body')).toContainText(/restricted to Street & Pop-Up Vendor/i);

        // Vendor signing in at /login routes seamlessly to /vendor/dashboard
        await page.goto('/login');
        await page.fill('input[name="email"]', 'vendor@nightlifebd.test');
        await page.fill('input[name="password"]', 'Vendor@2026!');
        await Promise.all([
            page.waitForURL(/\/vendor\/dashboard$/),
            page.click('button[type="submit"]'),
        ]);

        mon.assertNoErrors();
    });
});
