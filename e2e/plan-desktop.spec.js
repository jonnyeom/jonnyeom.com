import { devices, expect, test } from '@playwright/test';

const { defaultBrowserType: _unused, ...desktop } = devices['Desktop Chrome'];
test.use(desktop);

// The Monday `count` weeks after (or before) a Monday.
const addWeeks = (weekStart, count) => {
    const date = new Date(`${weekStart}T00:00:00Z`);
    date.setUTCDate(date.getUTCDate() + 7 * count);
    return date.toISOString().slice(0, 10);
};

let weeks;
let day;

test.beforeEach(async ({ page, context, baseURL }) => {
    await context.route((url) => url.origin !== baseURL, (route) => route.abort());
    await context.addCookies([{ name: 'PHPSESSID', value: process.env.E2E_SESSION_ID, url: baseURL }]);
    day = (id, name) => page.locator(`.ag-center-cols-container .ag-row[row-id="${id}"] [col-id="${name}"]`);

    await page.goto('/strava/plan');
    const rows = page.locator('.ag-center-cols-container .ag-row');
    await expect(rows.first()).toBeVisible();
    weeks = await rows.evaluateAll((elements) => elements
        .map((element) => element.getAttribute('row-id'))
        .toSorted()
        .toReversed()
        .slice(4)); // plan.spec.js uses the latest weeks.
});

const plan = async (page, cell, miles) => {
    await cell.click();
    await page.getByLabel('Run').fill(miles);
    await page.getByRole('button', { name: 'Done' }).click();
    await expect(cell).toHaveText(miles);
};

test('drags the corner of a day to copy it', async ({ page }) => {
    const popup = page.getByLabel('Run');

    await plan(page, day(weeks[3], 'Sun'), '6');

    const saves = [];
    const recordSave = (request) => request.method() === 'PUT' && saves.push(request.url());
    page.on('request', recordSave);

    const corner = day(weeks[3], 'Sun').locator('.strava-plan-fill');
    const drag = async (to) => {
        await day(weeks[3], 'Sun').hover();
        await corner.hover();
        await page.mouse.down();
        // Over the target and back: it is still a drag, not a click on the day.
        await day(to, 'Sun').hover();
        await expect(day(to, 'Sun')).toHaveCSS('background-color', 'rgba(57, 135, 229, 0.28)');
    };

    // Dropped where it started: nothing happens.
    await drag(weeks[1]);
    await day(weeks[3], 'Sun').hover();
    await page.mouse.up();
    await expect(popup).toBeHidden();
    await expect(day(weeks[1], 'Sun')).toHaveText('');

    // Cancelled with Escape.
    await drag(weeks[1]);
    await page.keyboard.press('Escape');
    await expect(day(weeks[1], 'Sun')).not.toHaveCSS('background-color', 'rgba(57, 135, 229, 0.28)');
    await page.mouse.up();

    // Up, to the later weeks. The first save since: the drags above saved nothing.
    expect(saves).toEqual([]);
    await drag(weeks[1]);
    await page.mouse.up();
    await expect(page.getByText(/^Copied Sun/)).toBeVisible();
    await expect(day(weeks[1], 'Sun')).toHaveText('6');
    await expect(day(weeks[2], 'Sun')).toHaveText('6');
    await expect(day(weeks[0], 'Sun')).toHaveText('');
    await expect(popup).toBeHidden();

    await page.reload();
    await expect(day(weeks[1], 'Sun')).toHaveText('6');
});

test('copies a day into the days selected with the keyboard held', async ({ page }) => {
    await plan(page, day(weeks[3], 'Mon'), '7');

    await day(weeks[3], 'Mon').click({ modifiers: ['ControlOrMeta'] });
    await page.keyboard.press('ControlOrMeta+c');
    await expect(page.getByText(/^Copied Mon/)).toBeVisible();

    // Shift+click: the range from the copied day.
    await day(weeks[1], 'Mon').click({ modifiers: ['Shift'] });
    await expect(day(weeks[2], 'Mon')).toHaveCSS('background-color', 'rgba(57, 135, 229, 0.28)');
    await page.keyboard.press('ControlOrMeta+v');
    await expect(day(weeks[1], 'Mon')).toHaveText('7');
    await expect(day(weeks[2], 'Mon')).toHaveText('7');
    expect(await page.evaluate(() => window.getSelection().toString())).toBe('');

    // Ctrl/⌘+click: single days.
    await page.keyboard.press('Escape');
    await expect(day(weeks[2], 'Mon')).not.toHaveCSS('background-color', 'rgba(57, 135, 229, 0.28)');
    await day(weeks[3], 'Mon').click({ modifiers: ['ControlOrMeta'] });
    await page.keyboard.press('ControlOrMeta+c');
    await day(weeks[0], 'Wed').click({ modifiers: ['ControlOrMeta'] });
    await day(weeks[0], 'Fri').click({ modifiers: ['ControlOrMeta'] });
    const saved = page.waitForResponse((response) => response.request().method() === 'PUT'
        && response.url().endsWith(weeks[0]));
    await page.keyboard.press('ControlOrMeta+v');
    await saved;
    await expect(page.getByLabel('Run')).toBeHidden();

    await page.reload();
    await expect(day(weeks[0], 'Wed')).toHaveText('7');
    await expect(day(weeks[0], 'Fri')).toHaveText('7');
    await expect(day(weeks[0], 'Thu')).toHaveText('');
    await expect(day(weeks[1], 'Mon')).toHaveText('7');
});

test('fits the grid in the page without scrolling sideways', async ({ page }) => {
    // The narrowest desktop and a wide screen: the table's container is a desktop's width.
    for (const width of [1024, 1440]) {
        await page.setViewportSize({ width, height: 900 });
        const viewport = page.locator('.strava-plan-grid .ag-center-cols-viewport');
        await expect.poll(() => viewport.evaluate((element) => element.scrollWidth - element.clientWidth)).toBeLessThanOrEqual(0);
    }
});

test('zooms the chart with Ctrl + scroll and its keys, and resets it', async ({ page }) => {
    // It shows 25 of the 26 weeks it loads first: room to zoom in.
    const chart = page.locator('.strava-weekly-chart');
    const reset = page.getByRole('button', { name: 'Reset zoom' });
    const box = await chart.boundingBox();
    await expect(reset).toHaveCount(0);

    // Without Ctrl, scrolling over the chart scrolls the page.
    await page.mouse.move(box.x + box.width / 2, box.y + box.height / 2);
    await page.mouse.wheel(0, 200);
    await expect.poll(() => page.evaluate(() => window.scrollY)).toBeGreaterThan(0);
    await expect(reset).toHaveCount(0);
    await page.evaluate(() => window.scrollTo(0, 0));

    const center = await chart.boundingBox();
    await page.mouse.move(center.x + center.width / 2, center.y + center.height / 2);
    // Scrolling up zooms in.
    await page.keyboard.down('Control');
    await page.mouse.wheel(0, -300);
    await page.keyboard.up('Control');
    await expect(reset).toBeVisible();

    // Reset loads no weeks (its view isn't an edge of the chart's weeks).
    const requests = [];
    page.on('request', (request) => request.url().includes('/api/strava/plans?') && requests.push(request.url()));
    await reset.click();
    await expect(reset).toHaveCount(0);
    await page.waitForTimeout(300);
    expect(requests).toEqual([]);

    // The keys: + zooms in, 0 resets.
    await chart.focus();
    await page.keyboard.press('+');
    await expect(reset).toBeVisible();
    await page.keyboard.press('0');
    await expect(reset).toHaveCount(0);
});

// The chart's requests for weeks from a week.
const weeksFrom = (from, count) => `/api/strava/plans?from=${from}&weeks=${count}`;

test('loads more weeks when the chart is panned to its first or last weeks', async ({ page }) => {
    const { currentWeek } = await (await page.request.get('/api/strava/plans')).json();
    const chart = page.locator('.strava-weekly-chart');
    // The number of weeks the chart has (its canvas's label says).
    const shownWeeks = () => chart.locator('canvas').getAttribute('aria-label').then((label) => Number(label.match(/for (\d+) weeks/)[1]));
    const requested = [];
    page.on('response', (response) => {
        const url = new URL(response.url());
        if (response.ok()) {
            requested.push(url.pathname + url.search);
        }
    });
    // Presses the key until the weeks are loaded: each press pans the chart by a fifth of its width.
    const panUntilLoaded = async (key, url) => {
        await chart.focus();
        for (let press = 0; press < 12 && !requested.includes(url); press++) {
            await page.keyboard.press(key);
            await page.waitForTimeout(150);
        }
        await expect.poll(() => requested).toContain(url);
    };

    // At first: 10 weeks before the current one to 15 after (and 4 more before, only for the averages).
    await expect.poll(shownWeeks).toBe(26);

    // At its last weeks, with 25 in view: the 30 after them, then 30 more. Its view also starts 1 week from
    // its first week: the first pan loads 30 earlier weeks too (and their 4 before, for the averages).
    await panUntilLoaded('ArrowRight', weeksFrom(addWeeks(currentWeek, 16), 30));
    await expect.poll(() => requested).toContain(weeksFrom(addWeeks(currentWeek, -44), 30));
    await expect.poll(shownWeeks).toBe(26 + 30 + 30);
    await panUntilLoaded('ArrowRight', weeksFrom(addWeeks(currentWeek, 46), 30));
    await expect.poll(shownWeeks).toBe(26 + 30 * 3);

    // At its first weeks: 30 more before them.
    await panUntilLoaded('ArrowLeft', weeksFrom(addWeeks(currentWeek, -74), 30));
    await expect.poll(shownWeeks).toBe(26 + 30 * 4);

    // Zoomed out, with more weeks in view: more at once, more than are in view (60, 120, or 240 as
    // 156 + 84).
    const before = requested.length;
    await chart.focus();
    for (let press = 0; press < 10; press++) {
        await page.keyboard.press('-');
        await page.waitForTimeout(150);
    }
    await expect.poll(() => requested.slice(before).some((url) => /&weeks=(60|120|156)$/.test(url))).toBe(true);
    await expect.poll(shownWeeks).toBeGreaterThan(26 + 30 * 4 + 60);
});
