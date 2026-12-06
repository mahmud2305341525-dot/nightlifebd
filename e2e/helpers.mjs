import { expect } from '@playwright/test';

/**
 * Attach pageerror & HTTP 5xx response monitors to a Playwright Page.
 * Fails cleanly via assertNoErrors() if any uncaught JS error or app 5xx occurs.
 */
export function monitorPage(page) {
    const pageErrors = [];
    const serverErrors = [];

    page.on('pageerror', (err) => {
        pageErrors.push(err.message || String(err));
    });

    page.on('response', (res) => {
        const url = res.url();
        // Only treat same-origin NightLifeBD responses >= 500 as fatal backend bugs;
        // external map tile CDNs can occasionally return 429/5xx without breaking UX.
        if (url.startsWith('http://127.0.0.1:8000') && res.status() >= 500) {
            serverErrors.push(`${res.status()} ${res.request().method()} ${url}`);
        }
    });

    return {
        pageErrors,
        serverErrors,
        assertNoErrors() {
            expect(pageErrors, `Uncaught JS pageerror(s): ${pageErrors.join(' | ')}`).toEqual([]);
            expect(serverErrors, `HTTP 5xx response(s): ${serverErrors.join(' | ')}`).toEqual([]);
        },
    };
}

export async function loginAsUser(page, email = 'user@test.com', password = 'password') {
    await page.goto('/login');
    await page.fill('input[name="email"]', email);
    await page.fill('input[name="password"]', password);
    await Promise.all([
        page.waitForURL((url) => !url.pathname.endsWith('/login')),
        page.click('button[type="submit"]'),
    ]);
}

export async function loginAsVendor(page, email = 'vendor@nightlifebd.test', password = 'Vendor@2026!') {
    await page.goto('/vendor/login');
    await page.fill('input[name="email"]', email);
    await page.fill('input[name="password"]', password);
    await Promise.all([
        page.waitForURL((url) => url.pathname.startsWith('/vendor/') && !url.pathname.endsWith('/login')),
        page.click('button[type="submit"]'),
    ]);
}
