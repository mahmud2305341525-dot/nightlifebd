import { test, expect } from '@playwright/test';
import { loginAsUser, loginAsVendor, monitorPage } from './helpers.mjs';

test.describe('Complete Vendor Portal CRUD, flash deals, reviews, live pin & booths', () => {
    test('verifies vendor menu CRUD, deal claim/redemption, review -> feedback, profile, live pin & booths', async ({ browser }) => {
        const vendorContext = await browser.newContext();
        const customerContext = await browser.newContext();

        const vendorPage = await vendorContext.newPage();
        const customerPage = await customerContext.newPage();

        const vendorMon = monitorPage(vendorPage);
        const customerMon = monitorPage(customerPage);

        try {
            await loginAsVendor(vendorPage, 'vendor@nightlifebd.test', 'Vendor@2026!');

            // 1. Menu CRUD (/vendor/menu): add item, toggle In-Stock / Sold Out, then delete
            await vendorPage.goto('/vendor/menu');
            await vendorPage.fill('form[action$="/vendor/menu"] input[name="name"]', 'E2E Test Chaap');
            await vendorPage.fill('form[action$="/vendor/menu"] input[name="category"]', 'Grill');
            await vendorPage.fill('form[action$="/vendor/menu"] input[name="price_bdt"]', '190');
            await Promise.all([
                vendorPage.waitForLoadState('domcontentloaded'),
                vendorPage.click('form[action$="/vendor/menu"] button[type="submit"]'),
            ]);
            const itemRow = vendorPage.locator('main div.p-4').filter({ hasText: 'E2E Test Chaap' }).first();
            await expect(itemRow).toBeVisible();

            await Promise.all([
                vendorPage.waitForLoadState('domcontentloaded'),
                itemRow.locator('form[action*="/toggle"] button').click(),
            ]);
            await expect(vendorPage.locator('main div.p-4').filter({ hasText: 'E2E Test Chaap' }).first()).toContainText('Sold Out');

            await Promise.all([
                vendorPage.waitForLoadState('domcontentloaded'),
                vendorPage.locator('main div.p-4').filter({ hasText: 'E2E Test Chaap' }).first().locator('form[action*="/vendor/menu/"] button:has-text("Delete")').click(),
            ]);
            await expect(vendorPage.locator('main div.p-4').filter({ hasText: 'E2E Test Chaap' })).toHaveCount(0);

            // Capture public stall path via counter-kit
            await vendorPage.goto('/vendor/counter-kit');
            const publicUrlText = (await vendorPage.locator('.font-mono.break-all').first().innerText()).trim();
            const publicStallPath = new URL(publicUrlText).pathname;

            // 2. Flash Deals lifecycle (/vendor/deals): publish -> customer claims -> vendor redeems -> pause
            await vendorPage.goto('/vendor/deals');
            await vendorPage.fill('form[action$="/vendor/deals"] input[name="title"]', 'E2E 10% Off Combo');
            await vendorPage.fill('form[action$="/vendor/deals"] input[name="discount_label"]', '10% OFF');
            await Promise.all([
                vendorPage.waitForLoadState('domcontentloaded'),
                vendorPage.click('form[action$="/vendor/deals"] button[type="submit"]'),
            ]);

            await loginAsUser(customerPage, 'user@test.com', 'password');
            await customerPage.goto(publicStallPath);
            const dealCard = customerPage.locator('div').filter({ hasText: 'E2E 10% Off Combo' }).first();
            await expect(dealCard).toBeVisible();
            await Promise.all([
                customerPage.waitForLoadState('domcontentloaded'),
                dealCard.locator('form[action*="/deals/"] button').click(),
            ]);
            const codeBadge = customerPage.locator('span').filter({ hasText: /VND-[A-Z0-9]+/ }).first();
            await expect(codeBadge).toBeVisible();
            const matchCode = (await codeBadge.innerText()).match(/VND-[A-Z0-9]+/);
            expect(matchCode).not.toBeNull();
            const claimCode = matchCode[0];

            await vendorPage.goto('/vendor/deals');
            await vendorPage.fill('form[action$="/vendor/deals/redeem"] input[name="claim_code"]', claimCode);
            await Promise.all([
                vendorPage.waitForLoadState('domcontentloaded'),
                vendorPage.click('form[action$="/vendor/deals/redeem"] button[type="submit"]'),
            ]);
            await expect(vendorPage.locator('body')).toContainText(/redeemed|confirmed/i);

            // Pause the temporary E2E deal cleanly
            const dealRow = vendorPage.locator('main div.p-4').filter({ hasText: 'E2E 10% Off Combo' }).first();
            await Promise.all([
                vendorPage.waitForLoadState('domcontentloaded'),
                dealRow.locator('form[action*="/toggle"] button').click(),
            ]);

            // 3. Customer review -> vendor /vendor/feedback
            await customerPage.goto(publicStallPath);
            await customerPage.fill('form[action*="/reviews"] input[name="comment"]', 'E2E clean prep corner review');
            await Promise.all([
                customerPage.waitForLoadState('domcontentloaded'),
                customerPage.click('form[action*="/reviews"] button[type="submit"]'),
            ]);
            await vendorPage.goto('/vendor/feedback');
            await expect(vendorPage.locator('body')).toContainText('E2E clean prep corner review');

            // 4. Profile Bangla QR settings, live map click -> coordinate update, and Event Booths
            await vendorPage.goto('/vendor/profile');
            await expect(vendorPage.locator('input[name="accepts_bangla_qr"]')).toBeVisible();

            await vendorPage.goto('/vendor/live');
            const beforeLat = await vendorPage.locator('#live_lat').inputValue();
            const vMapBox = await vendorPage.locator('#vendor-live-map').boundingBox();
            expect(vMapBox).not.toBeNull();
            await vendorPage.mouse.click(vMapBox.x + vMapBox.width * 0.35, vMapBox.y + vMapBox.height * 0.35);
            const afterLat = await vendorPage.locator('#live_lat').inputValue();
            expect(afterLat).not.toBe(beforeLat);

            await vendorPage.goto('/vendor/events');
            await expect(vendorPage.locator('main')).toContainText(/Events Accepting Vendor Booths/i);
            const passLink = vendorPage.locator('a[href*="/vendor/booths/"][href$="/pass"]').first();
            if ((await passLink.count()) > 0) {
                await passLink.click();
                await expect(vendorPage.locator('#vendor-qr-canvas')).toBeVisible();
            }

            vendorMon.assertNoErrors();
            customerMon.assertNoErrors();
        } finally {
            await vendorContext.close();
            await customerContext.close();
        }
    });
});
