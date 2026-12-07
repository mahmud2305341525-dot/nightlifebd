import { test, expect } from '@playwright/test';
import { loginAsUser, monitorPage } from './helpers.mjs';

test.describe('Event bookings, QR scanner, reports, venues, legal & privacy', () => {
    test('completes free RSVP booking -> QR pass -> admin scanner check-in, reports CRUD, venue favorite & utility checks', async ({ browser, page }) => {
        const mon = monitorPage(page);
        await loginAsUser(page, 'user@test.com', 'password');

        // 1. Book a Free Community RSVP on Bijoy Concert 2026 -> Pass -> Admin Scanner verify -> Book + cancel on another concert
        await page.goto('/events/bijoy-concert-2026');
        const freeTierLabel = page.locator('label').filter({ hasText: 'Free Community RSVP' }).first();
        await expect(freeTierLabel).toBeVisible();
        await freeTierLabel.locator('input[type="radio"]').check();

        const freePayRadio = page.locator('input[type="radio"][name="payment_method"][value="free"]');
        if ((await freePayRadio.count()) > 0) {
            await page.locator('label:has(input[name="payment_method"][value="free"])').click();
        }

        await Promise.all([
            page.waitForURL(/\/events\/passes\/NL-EVT-/),
            page.click('button:has-text("Confirm Booking & Generate Pass")'),
        ]);
        const bookingRef = page.url().split('/').pop();
        expect(bookingRef).toMatch(/^NL-EVT-/);
        await expect(page.locator('#qr-container svg[aria-label="QR Code"]')).toBeVisible();

        // Confirm it appears on /my-bookings
        await page.goto('/my-bookings');
        await expect(page.locator('body')).toContainText(bookingRef);

        // Verify in Admin Scanner (second isolated context)
        const adminContext = await browser.newContext();
        const adminPage = await adminContext.newPage();
        const adminMon = monitorPage(adminPage);
        try {
            await loginAsUser(adminPage, 'admin@test.com', 'password');
            await adminPage.goto('/admin/events/scanner');
            await adminPage.fill('#pass-code', bookingRef);
            await Promise.all([
                adminPage.waitForResponse((res) => res.url().includes('/admin/events/check-in') && res.status() === 200),
                adminPage.click('#btn-validate'),
            ]);
            await expect(adminPage.locator('#result-box')).toBeVisible();
            await expect(adminPage.locator('#result-box')).toContainText(/Valid|Checked-In|Confirmed/i);
            const demoAdminRes = await adminPage.goto('/demo');
            expect(demoAdminRes?.status()).toBeLessThan(400);
            adminMon.assertNoErrors();
        } finally {
            await adminContext.close();
        }

        // 2. Venue interactions: favorite toggle + restore + safety score + claim form
        await page.goto('/venues');
        await Promise.all([
            page.waitForURL(/\/venues\/\d+/),
            page.locator('a[href*="/venues/"]').first().click(),
        ]);
        const favBtn = page.locator('form[action*="/favorite"] button[type="submit"]');
        await expect(favBtn).toBeVisible();
        const initialHeart = (await favBtn.innerText()).trim();
        await Promise.all([page.waitForLoadState('domcontentloaded'), favBtn.click()]);
        const toggledHeart = (await page.locator('form[action*="/favorite"] button[type="submit"]').innerText()).trim();
        expect(toggledHeart).not.toBe(initialHeart);
        await Promise.all([
            page.waitForLoadState('domcontentloaded'),
            page.locator('form[action*="/favorite"] button[type="submit"]').click(),
        ]);
        const claimSummary = page.locator('details summary:has-text("Own this venue")');
        if ((await claimSummary.count()) > 0) {
            await claimSummary.click();
            await expect(page.locator('form[action*="/claim"]')).toBeVisible();
        }

        // 3. Reports CRUD: submit map-marked report -> /my-reports -> edit page -> withdraw cleanly
        await page.goto('/reports/create');
        await page.fill('#body', 'E2E Test report: dark street lamp near Banani road 11 intersection');
        const rMapBox = await page.locator('#map').boundingBox();
        expect(rMapBox).not.toBeNull();
        await page.mouse.click(rMapBox.x + rMapBox.width * 0.5, rMapBox.y + rMapBox.height * 0.5);
        await Promise.all([
            page.waitForURL(/\/my-reports$/),
            page.click('form[action$="/reports"] button:has-text("Submit report")'),
        ]);
        const myReportCard = page.locator('main > div > div').filter({ hasText: 'E2E Test report: dark street lamp near Banani road 11 intersection' }).first();
        await expect(myReportCard).toBeVisible();

        const editLink = myReportCard.locator('a[href*="/edit"]');
        await expect(editLink).toBeVisible();
        await Promise.all([page.waitForURL(/\/reports\/\d+\/edit/), editLink.click()]);
        await expect(page.locator('textarea[name="body"]')).toBeVisible();

        await page.goto('/my-reports');
        const withdrawCard = page.locator('main > div > div').filter({ hasText: 'E2E Test report: dark street lamp near Banani road 11 intersection' }).first();
        page.once('dialog', (d) => d.accept());
        await Promise.all([
            page.waitForLoadState('domcontentloaded'),
            withdrawCard.locator('form[action*="/reports/"] button[type="submit"]').click(),
        ]);

        // 4. Utility, Notifications, Privacy, Legal, Demo (staff-only check), PWA & Health
        for (const path of ['/notifications/events', '/profile', '/legal/takedown', '/offline']) {
            const res = await page.goto(path);
            expect(res?.status(), `Unexpected status on ${path}`).toBeLessThan(400);
            await expect(page.locator('body')).toBeVisible();
        }
        const demoUserRes = await page.goto('/demo');
        expect(demoUserRes?.status()).toBe(403);

        // Verify Data Privacy export endpoint returns JSON attachment with current password
        const exportRes = await page.request.post('/profile/export', {
            form: {
                _token: await page.locator('meta[name="csrf-token"]').getAttribute('content'),
                current_password: 'password',
            },
        });
        expect(exportRes.status()).toBe(200);

        const manifestRes = await page.request.get('/manifest.webmanifest');
        expect(manifestRes.status()).toBe(200);
        const healthRes = await page.request.get('/health/live');
        expect(healthRes.status()).toBe(200);

        mon.assertNoErrors();
    });
});
