import { test, expect } from '@playwright/test';
import { loginAsUser, monitorPage } from './helpers.mjs';

test.describe('Personal safety tools, live trip sharing, fake call, planner & near me', () => {
    test('verifies contacts, safety timer, PIN-protected live trip, fake call, SOS modal, planner, near-me & dark spot UI', async ({ browser, page }) => {
        const mon = monitorPage(page);
        await loginAsUser(page, 'user@test.com', 'password');

        // 1. Emergency Contacts (/contacts): create temporary contact and remove cleanly
        await page.goto('/contacts');
        await page.fill('form[action*="/contacts"] input[name="name"]', 'E2E Safety Circle');
        await page.fill('form[action*="/contacts"] input[name="phone"]', '01711000999');
        await page.fill('form[action*="/contacts"] input[name="relation"]', 'Friend');
        await Promise.all([
            page.waitForLoadState('domcontentloaded'),
            page.click('form[action*="/contacts"] button[type="submit"]'),
        ]);
        const contactRow = page.locator('ul li').filter({ hasText: 'E2E Safety Circle' }).first();
        await expect(contactRow).toBeVisible();

        // 2. Safety Timer (/timer): start 10-min countdown & confirm "I am safe"
        await page.goto('/timer');
        // End an existing running timer first if any remained from earlier manual runs
        const existingConfirm = page.locator('form[action*="/confirm"] button');
        if ((await existingConfirm.count()) > 0) {
            await Promise.all([page.waitForLoadState('domcontentloaded'), existingConfirm.first().click()]);
        }
        await page.click('button.quick[data-m="10"]');
        await page.fill('input[name="note"]', 'E2E Walk Home Test');
        await Promise.all([
            page.waitForLoadState('domcontentloaded'),
            page.click('form[action$="/timer"] button[type="submit"]'),
        ]);
        await expect(page.locator('#wwm-widget')).toBeVisible();
        await expect(page.locator('#wwm-digits')).toBeVisible();
        await Promise.all([
            page.waitForLoadState('domcontentloaded'),
            page.click('form[action*="/confirm"] button[type="submit"]'),
        ]);
        await expect(page.locator('#wwm-widget')).toHaveCount(0);

        // 3. Live Trip Tracker (/trips): create PIN-protected trip, unlock in incognito, then end safely
        await page.goto('/trips');
        const activeTripLink = page.locator('a[href*="/trips/"]').filter({ hasText: /^open$/i }).first();
        if ((await activeTripLink.count()) > 0) {
            await Promise.all([page.waitForURL(/\/trips\/.+/), activeTripLink.click()]);
            await Promise.all([
                page.waitForLoadState('domcontentloaded'),
                page.locator('form[action*="/end"] button').first().click(),
            ]);
            await page.goto('/trips');
        }
        await page.fill('input[name="destination"]', 'E2E Dhanmondi Destination');
        await page.fill('input[name="share_pin"]', '2468');
        await Promise.all([
            page.waitForURL(/\/trips\/.+/),
            page.locator('form[action$="/trips"] button').first().click(),
        ]);
        await expect(page.locator('#map')).toBeVisible();
        const shareUrl = await page.locator('#link').inputValue();
        expect(shareUrl).toContain('/track/');

        const guestContext = await browser.newContext();
        const guestPage = await guestContext.newPage();
        const guestMon = monitorPage(guestPage);
        try {
            await guestPage.goto(shareUrl);
            await expect(guestPage.locator('input[name="pin"]')).toBeVisible();
            await guestPage.fill('input[name="pin"]', '2468');
            await Promise.all([
                guestPage.waitForLoadState('domcontentloaded'),
                guestPage.click('button[type="submit"], form button'),
            ]);
            await expect(guestPage.locator('#map')).toBeVisible();
            await expect(guestPage.locator('#bar')).toContainText('E2E Dhanmondi Destination');
            guestMon.assertNoErrors();
        } finally {
            await guestContext.close();
        }

        await Promise.all([
            page.waitForLoadState('domcontentloaded'),
            page.locator('form[action*="/end"] button').first().click(),
        ]);

        // Clean up the temporary emergency contact
        await page.goto('/contacts');
        const removeBtn = page.locator('ul li').filter({ hasText: 'E2E Safety Circle' }).first().locator('form[action*="/contacts/"] button');
        await Promise.all([
            page.waitForLoadState('domcontentloaded'),
            removeBtn.click(),
        ]);
        await expect(page.locator('ul li').filter({ hasText: 'E2E Safety Circle' })).toHaveCount(0);

        // 4. Fake Call (/fake-call): trigger incoming call, accept, decline
        await page.goto('/fake-call');
        await page.selectOption('#delay', '0');
        await page.click('#start');
        await expect(page.locator('#call')).toBeVisible();
        await page.click('#accept');
        await expect(page.locator('#c-time')).toBeVisible();
        await page.click('#decline');
        await expect(page.locator('#call')).toHaveClass(/hidden/);

        // 5. SOS (/sos): controls + confirmation modal open/close cleanly
        await page.goto('/sos');
        await expect(page.locator('#siren-btn')).toBeVisible();
        await page.locator('button:has-text("SOS")').first().click();
        await expect(page.locator('#sos-modal')).toBeVisible();
        await page.click('#sos-close');

        // 6. Night Planner (/planner): 1-click preset & generate itinerary stops
        await page.goto('/planner');
        await page.locator('button[onclick*="fillPrompt"]').first().click();
        await Promise.all([
            page.waitForLoadState('domcontentloaded'),
            page.click('#plan-btn'),
        ]);
        await expect(page.locator('ol li').first()).toBeVisible();

        // 7. Near Me (/near-me)
        await page.goto('/near-me');
        await expect(page.locator('#map.leaflet-container')).toBeVisible();
        await expect(page.locator('#vendor-list')).toBeAttached();

        // 8. Dark Spot reporting UI + submission (/route)
        await page.goto('/route');
        await expect(page.locator('#dark-mode')).toBeVisible();
        await page.click('#dark-mode');
        await expect(page.locator('#dark-mode')).toContainText(/click the dark spot/i);
        const box = await page.locator('#map').boundingBox();
        expect(box).not.toBeNull();
        await Promise.all([
            page.waitForResponse((res) => res.url().includes('/dark-spots') && res.status() < 400),
            page.mouse.click(box.x + box.width * 0.5, box.y + box.height * 0.5),
        ]);

        mon.assertNoErrors();
    });
});
