import { test, expect } from '@playwright/test';
import { monitorPage } from './helpers.mjs';

test.describe('Heatmap command center & Safe Route navigation maps', () => {
    test('heatmap renders WebGL map, zone audit, solo mode, live feed & time scrubber', async ({ page }) => {
        const mon = monitorPage(page);

        await page.goto('/heatmap');
        await expect(page.locator('#map.leaflet-container')).toBeVisible();

        // Wait for area leaderboard cards populated by /api/heat
        const firstAreaCard = page.locator('#leaderboard-list .area-card').first();
        await expect(firstAreaCard).toBeVisible({ timeout: 15_000 });
        await firstAreaCard.click();

        // Zone Audit panel opens with live score, grade, and 4 nearest lifelines
        await expect(page.locator('#panel-audit')).toBeVisible();
        await expect(page.locator('#audit-content')).toBeVisible({ timeout: 15_000 });
        await expect(page.locator('#zi-score')).not.toHaveText('--');
        await expect(page.locator('#zi-grade')).toHaveText(/^[A-FU]$/);
        await expect(page.locator('#zi-lifelines > *')).toHaveCount(4);

        // Toggle Solo Night Mode
        await page.click('#preset-solo');
        await expect(page.locator('#preset-solo')).toHaveAttribute('class', /emerald|indigo/);

        // Switch to Live Feed
        await page.click('.cc-tab[data-tab="feed"]');
        await expect(page.locator('#panel-feed')).toBeVisible();

        // Step Time-of-Night Scrubber
        await page.click('.time-btn[data-bucket="late_night"]');
        await expect(page.locator('.time-btn[data-bucket="late_night"]')).toHaveAttribute('class', /bg-indigo-600/);
        await page.click('.time-btn[data-bucket="after_midnight"]');
        await expect(page.locator('.time-btn[data-bucket="after_midnight"]')).toHaveAttribute('class', /bg-indigo-600/);

        mon.assertNoErrors();
    });

    test('route finder switches Night/Street/Satellite, shows MRT Catcher & computes Dhaka route', async ({ page }) => {
        const mon = monitorPage(page);

        await page.goto('/route');
        await expect(page.locator('#map.leaflet-container')).toBeVisible();

        // Switch Night -> Street -> Satellite -> Night
        const switcher = page.locator('.nl-map-switcher');
        await expect(switcher).toBeVisible();
        await switcher.locator('button[data-style="street"]').click();
        await expect(switcher.locator('button[data-style="street"]')).toHaveAttribute('aria-pressed', 'true');
        await switcher.locator('button[data-style="satellite"]').click();
        await expect(switcher.locator('button[data-style="satellite"]')).toHaveAttribute('aria-pressed', 'true');
        await switcher.locator('button[data-style="night"]').click();
        await expect(switcher.locator('button[data-style="night"]')).toHaveAttribute('aria-pressed', 'true');

        // MRT Line 6 Last-Train Catcher widget renders
        await expect(page.locator('body')).toContainText('MRT Line 6');

        // Set Start A by clicking the map & Destination B from featured Dhaka venue select
        await page.click('#btn-a-map');
        const mapBox = await page.locator('#map').boundingBox();
        expect(mapBox).not.toBeNull();
        await page.mouse.click(mapBox.x + mapBox.width * 0.45, mapBox.y + mapBox.height * 0.45);
        await expect(page.locator('#a-txt')).not.toHaveText('');

        await page.locator('#b-venue').selectOption({ index: 1 });
        await expect(page.locator('#b-txt')).not.toHaveText('');

        // Compute route
        await Promise.all([
            page.waitForResponse((res) => res.url().includes('/route/compute') && res.status() === 200),
            page.click('#go'),
        ]);

        // Verify Pareto comparison summary cards & corridor/map overlays appear
        await expect(page.locator('#result')).toBeVisible();
        await expect(page.locator('#result .pareto-card').first()).toBeVisible();
        await expect(page.locator('#result')).toContainText(/Grade|Unrated/);

        // If ORS turn-by-turn steps were returned, verify drawer expands cleanly
        const stepsDetails = page.locator('#steps-drawer details');
        if ((await stepsDetails.count()) > 0) {
            await expect(stepsDetails).toBeVisible();
            await stepsDetails.locator('summary').click();
            await expect(stepsDetails.locator('ol li').first()).toBeVisible();
        }

        mon.assertNoErrors();
    });
});
