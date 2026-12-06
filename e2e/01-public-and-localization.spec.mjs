import { test, expect } from '@playwright/test';
import { monitorPage } from './helpers.mjs';

test.describe('Public discovery, events, EN/BN localization & auth switchers', () => {
    test('discovers venues, concerts, vendors, toggles EN/BN, and verifies portal switchers', async ({ page }) => {
        const mon = monitorPage(page);

        // 1. Homepage
        await page.goto('/');
        await expect(page).toHaveTitle(/NightLifeBD/i);
        await expect(page.locator('body')).toContainText('NightLifeBD');

        // 2. Venues index -> click into first venue detail page
        await page.goto('/venues');
        await expect(page.locator('#map')).toBeVisible();
        const firstVenueLink = page.locator('a[href*="/venues/"]').first();
        await expect(firstVenueLink).toBeVisible();
        await Promise.all([
            page.waitForURL(/\/venues\/\d+/),
            firstVenueLink.click(),
        ]);
        await expect(page.locator('h1, h2').first()).toBeVisible();

        // 3. Events index: zero placeholder names + all 5 category tabs + concert detail map
        await page.goto('/events');
        const eventsBody = await page.locator('body').innerText();
        expect(eventsBody).not.toMatch(/\bEvent\s*1\b/);
        expect(eventsBody).not.toMatch(/\bVenue\s*6\b/);
        expect(eventsBody).not.toMatch(/\bArea\s*5\b/);

        const categoryLabels = [
            'Rock / Live Concert',
            'Acoustic / Indie Gig',
            'Night Festival',
            'Street Food & Night Market',
            'Cultural & Art Show',
        ];
        for (const label of categoryLabels) {
            const tab = page.getByRole('link', { name: label, exact: true });
            await expect(tab).toBeVisible();
            await tab.click();
            await page.waitForLoadState('domcontentloaded');
        }

        // Return to All Categories and open a real Dhaka concert detail page
        await page.goto('/events');
        const concertDetailLink = page.locator('a[href*="/events/"]').filter({ hasNotText: /passes|bookings/i }).first();
        await expect(concertDetailLink).toBeVisible();
        await Promise.all([
            page.waitForURL(/\/events\/.+/),
            concertDetailLink.click(),
        ]);
        await expect(page.locator('#c-map')).toBeVisible();

        // 4. Street Vendors directory -> stall detail page
        await page.goto('/vendors');
        const firstVendorLink = page.locator('a[href*="/vendors/"]').first();
        await expect(firstVendorLink).toBeVisible();
        await Promise.all([
            page.waitForURL(/\/vendors\/\d+/),
            firstVendorLink.click(),
        ]);
        await expect(page.locator('h1').first()).toBeVisible();

        // 5. How it works
        await page.goto('/how-it-works');
        await expect(page.locator('main')).toBeVisible();

        // 6. Navbar EN -> বাং -> EN language switch
        await page.goto('/');
        await Promise.all([
            page.waitForLoadState('domcontentloaded'),
            page.locator('nav a[href$="/lang/bn"]').first().click(),
        ]);
        const bnText = await page.locator('body').innerText();
        expect(/[\u0980-\u09FF]/.test(bnText)).toBeTruthy();

        await Promise.all([
            page.waitForLoadState('domcontentloaded'),
            page.locator('nav a[href$="/lang/en"]').first().click(),
        ]);
        await expect(page.getByRole('navigation', { name: 'Primary navigation' })).toContainText(/Explore|Safe Route|Heatmap/);

        // 7. Auth portal switchers across /login, /vendor/login, /register, /vendor/register
        await page.goto('/login');
        const toVendorLogin = page.locator('a[href$="/vendor/login"]').first();
        await expect(toVendorLogin).toBeVisible();
        await Promise.all([
            page.waitForURL(/\/vendor\/login$/),
            toVendorLogin.click(),
        ]);

        const backToUserLogin = page.locator('a[href$="/login"]').first();
        await expect(backToUserLogin).toBeVisible();
        await Promise.all([
            page.waitForURL(/\/login$/),
            backToUserLogin.click(),
        ]);

        await page.goto('/register');
        await expect(page.locator('body')).toContainText('Nightlife User');
        await expect(page.locator('body')).toContainText('Brick-and-Mortar Venue Owner');
        const toVendorReg = page.locator('a[href$="/vendor/register"]').first();
        await expect(toVendorReg).toBeVisible();
        await Promise.all([
            page.waitForURL(/\/vendor\/register$/),
            toVendorReg.click(),
        ]);

        const backToUserReg = page.locator('a[href$="/register"]').first();
        await expect(backToUserReg).toBeVisible();
        await Promise.all([
            page.waitForURL(/\/register$/),
            backToUserReg.click(),
        ]);

        mon.assertNoErrors();
    });
});
