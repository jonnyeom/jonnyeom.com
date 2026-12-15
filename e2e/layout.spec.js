import { expect, test } from '@playwright/test';

// The Strava pages are private: the tests below are connected (tests/E2E/setup.php). Strava can't be
// reached here: the Progress page's Refresh on opening is blocked (without a stored token it would
// disconnect the session the specs share).
const connect = async (context, baseURL) => {
    await context.route('**/_components/WeeklyStatsTable/refresh**', (route) => route.abort());
    await context.addCookies([{ name: 'PHPSESSID', value: process.env.E2E_SESSION_ID, url: baseURL }]);
};

test('the Strava pages send a visitor who is not connected to Connect', async ({ page, context, baseURL }) => {
    await context.route((url) => url.origin !== baseURL, (route) => route.abort());
    for (const path of ['/strava', '/strava/plan']) {
        await page.goto(path);
        await expect(page).toHaveURL(/\/strava\/connect\/entry$/);
        await expect(page.getByAltText('Connect with Strava')).toBeVisible();
    }
});

// On a phone (the default device), nothing makes the page wider than the screen: wide tables scroll
// inside their own box.
for (const [name, path] of [['Progress', '/strava'], ['Plan', '/strava/plan']]) {
    test(`the ${name} page doesn't scroll sideways on a phone`, async ({ page, context, baseURL }) => {
        await context.route((url) => url.origin !== baseURL, (route) => route.abort());
        await connect(context, baseURL);
        await page.goto(path);
        await expect(page.locator('.strava-weekly-chart canvas')).toBeVisible();
        await expect(page.locator('table, .ag-root').first()).toBeVisible();

        const overflow = () => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
        await expect.poll(overflow).toBeLessThanOrEqual(0);
    });
}

test('a vertical swipe over the chart scrolls the page on a phone', async ({ page, context, baseURL }) => {
    await context.route((url) => url.origin !== baseURL, (route) => route.abort());
    await connect(context, baseURL);
    await page.goto('/strava');
    const canvas = page.locator('.strava-weekly-chart canvas');
    await expect(canvas).toBeVisible();

    // The zoom takes horizontal drags and pinches only; vertical ones are the browser's (the page scrolls).
    await expect.poll(() => canvas.evaluate((element) => getComputedStyle(element).touchAction)).toBe('pan-y');
});

test('opening the Progress page refreshes it from Strava', async ({ page, context, baseURL }) => {
    await context.route((url) => url.origin !== baseURL, (route) => route.abort());
    await connect(context, baseURL);
    const refresh = page.waitForRequest('**/_components/WeeklyStatsTable/refresh**');
    await page.goto('/strava');
    await refresh;
    await expect(page.locator('.strava-weekly-chart canvas')).toBeVisible();
});
