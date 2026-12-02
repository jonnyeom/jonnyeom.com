import { expect, test } from '@playwright/test';

// On a phone (the default device), nothing makes the page wider than the screen: wide tables scroll
// inside their own box.
for (const [name, path] of [['Progress', '/strava'], ['Plan', '/strava/plan']]) {
    test(`the ${name} page doesn't scroll sideways on a phone`, async ({ page, context, baseURL }) => {
        await context.route((url) => url.origin !== baseURL, (route) => route.abort());
        await page.goto(path);
        await expect(page.locator('.strava-weekly-chart canvas')).toBeVisible();
        await expect(page.locator('table, .ag-root').first()).toBeVisible();

        const overflow = () => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
        await expect.poll(overflow).toBeLessThanOrEqual(0);
    });
}

test('a vertical swipe over the chart scrolls the page on a phone', async ({ page, context, baseURL }) => {
    await context.route((url) => url.origin !== baseURL, (route) => route.abort());
    await page.goto('/strava');
    const canvas = page.locator('.strava-weekly-chart canvas');
    await expect(canvas).toBeVisible();

    // The zoom takes horizontal drags and pinches only; vertical ones are the browser's (the page scrolls).
    await expect.poll(() => canvas.evaluate((element) => getComputedStyle(element).touchAction)).toBe('pan-y');
});
