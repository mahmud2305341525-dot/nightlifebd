import { test, expect } from '@playwright/test';
import { loginAsUser, loginAsVendor, monitorPage } from './helpers.mjs';

test.describe('Isolated Vendor Portal, two-way firewall & real-time dual-context pickup sync', () => {
    test('verifies vendor workspace, firewall, broadcast propagation, and live pickup sync', async ({ browser }) => {
        const vendorContext = await browser.newContext();
        const customerContext = await browser.newContext();

        const vendorPage = await vendorContext.newPage();
        const customerPage = await customerContext.newPage();

        const vendorMon = monitorPage(vendorPage);
        const customerMon = monitorPage(customerPage);

        try {
            // 1. Sign in as demo approved vendor in vendorContext
            await loginAsVendor(vendorPage, 'vendor@nightlifebd.test', 'Vendor@2026!');
            await expect(vendorPage).toHaveURL(/\/vendor\/dashboard$/);
            await expect(vendorPage.locator('body')).toContainText('Operational Readiness');

            // Verify all core vendor portal routes
            await vendorPage.goto('/vendor/live');
            await expect(vendorPage.locator('#vendor-live-map')).toBeVisible();
            await expect(vendorPage.locator('body')).toContainText('Tonight & Upcoming Crowd Hotspots');

            // Ensure stall is currently LIVE for public pickup check
            await vendorPage.click('button:has-text("Update Live Shift"), button:has-text("Go Live Tonight")');
            await vendorPage.waitForLoadState('domcontentloaded');

            for (const vRoute of ['/vendor/menu', '/vendor/deals', '/vendor/events', '/vendor/profile']) {
                const r = await vendorPage.goto(vRoute);
                expect(r?.status(), `Vendor route ${vRoute} failed`).toBeLessThan(400);
                await expect(vendorPage.locator('main')).toBeVisible();
            }

            // Counter QR Kit: inline scannable <svg> + public stall link
            await vendorPage.goto('/vendor/counter-kit');
            await expect(vendorPage.locator('main svg')).toBeVisible();
            await expect(vendorPage.locator('body')).toContainText('Verified on NightLifeBD');
            const publicUrlText = (await vendorPage.locator('.font-mono.break-all').first().innerText()).trim();
            const publicStallPath = new URL(publicUrlText).pathname;

            // Vendor Two-Way Firewall: consumer routes bounce vendor back to /vendor/dashboard
            await vendorPage.goto('/dashboard');
            await expect(vendorPage).toHaveURL(/\/vendor\/dashboard$/);
            await vendorPage.goto('/sos');
            await expect(vendorPage).toHaveURL(/\/vendor\/dashboard$/);

            // 2. Vendor updates prep time (25 min) & live broadcast on /vendor/orders
            await vendorPage.goto('/vendor/orders');
            await Promise.all([
                vendorPage.waitForLoadState('domcontentloaded'),
                vendorPage.locator('button:has-text("~25 min")').first().click(),
            ]);
            const testAnnouncement = 'E2E Live Test: Hot Beef Chaap Ready';
            await vendorPage.fill('#orders_live_announcement', testAnnouncement);
            await Promise.all([
                vendorPage.waitForLoadState('domcontentloaded'),
                vendorPage.click('button:has-text("Broadcast")'),
            ]);

            // 3. Customer signs in & verifies live prep time + broadcast on public stall page
            await loginAsUser(customerPage, 'user@test.com', 'password');
            await customerPage.goto(publicStallPath);
            await expect(customerPage.locator('body')).toContainText('~25 min prep');
            await expect(customerPage.locator('body')).toContainText(testAnnouncement);

            // Customer reserves a Quick Pickup Token (PKP-...)
            const firstQtyInput = customerPage.locator('form[action*="/pickup"] input[type="number"]').first();
            await expect(firstQtyInput).toBeVisible();
            await firstQtyInput.fill('1');
            await Promise.all([
                customerPage.waitForURL(/\/my-pickups$/),
                customerPage.locator('form[action*="/pickup"] button[type="submit"]').click(),
            ]);

            const customerRow = customerPage.locator('#pickups-list [data-pickup-id]').first();
            await expect(customerRow).toBeVisible();
            const tokenCode = (await customerRow.locator('.font-mono').first().innerText()).trim();
            expect(tokenCode).toMatch(/^PKP-/);

            // 4. Vendor advances the new PKP token: Start Preparing -> Mark Ready
            await vendorPage.goto('/vendor/orders');
            const vendorTokenCard = vendorPage.locator('#vendor-orders-list > div').filter({ hasText: tokenCode }).first();
            await expect(vendorTokenCard).toBeVisible();

            await Promise.all([
                vendorPage.waitForLoadState('domcontentloaded'),
                vendorTokenCard.locator('button:has-text("Start Preparing")').click(),
            ]);

            const preparingCard = vendorPage.locator('#vendor-orders-list > div').filter({ hasText: tokenCode }).first();
            await expect(preparingCard).toBeVisible();
            await Promise.all([
                vendorPage.waitForLoadState('domcontentloaded'),
                preparingCard.locator('button:has-text("Mark Ready")').click(),
            ]);

            // 5. Customer /my-pickups updates to "Ready" automatically via Live Sync (NO page.reload)
            const syncedRow = customerPage.locator('#pickups-list [data-pickup-id]').filter({ hasText: tokenCode }).first();
            await expect(syncedRow).toHaveAttribute('data-status', 'ready', { timeout: 15_000 });

            // 6. Cleanup: restore vendor prep time (10 min), clear broadcast & close out E2E token
            const readyCard = vendorPage.locator('#vendor-orders-list > div').filter({ hasText: tokenCode }).first();
            if ((await readyCard.locator('button:has-text("Mark Picked Up")').count()) > 0) {
                await Promise.all([
                    vendorPage.waitForLoadState('domcontentloaded'),
                    readyCard.locator('button:has-text("Mark Picked Up")').click(),
                ]);
            }
            await Promise.all([
                vendorPage.waitForLoadState('domcontentloaded'),
                vendorPage.locator('button:has-text("~10 min")').first().click(),
            ]);
            const clearBtn = vendorPage.locator('button[name="clear_announcement"]');
            if ((await clearBtn.count()) > 0) {
                await Promise.all([
                    vendorPage.waitForLoadState('domcontentloaded'),
                    clearBtn.click(),
                ]);
            }

            vendorMon.assertNoErrors();
            customerMon.assertNoErrors();
        } finally {
            await vendorContext.close();
            await customerContext.close();
        }
    });
});
