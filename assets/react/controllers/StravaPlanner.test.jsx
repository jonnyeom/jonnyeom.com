import { act, cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import React from 'react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import PlanChart from '../components/PlanChart.jsx';
import { addWeeks } from '../plan.js';
import StravaPlanner from './StravaPlanner.jsx';

// Chart.js needs a real canvas, which jsdom doesn't have.
vi.mock('../components/PlanChart.jsx', () => ({ default: vi.fn(() => null) }));

const week = (weekStart, days = [], notes = null, actual = null, plannedAverage = null) => ({
    weekStart,
    days,
    notes,
    actual,
    plannedAverage,
});

// With the planned 5-week averages the API calculates.
const WEEKS = [
    week('2026-11-16', { Mon: { Run: 5 }, Sat: { Bike: 35 } }, null, { totalMiles: 14, fiveWeekAverage: 12 }, 3.4),
    week('2026-11-23', { Wed: { Run: 4 } }, null, null, 4),
    week('2026-11-30'),
];

const json = (body, status = 200) => Promise.resolve(new Response(JSON.stringify(body), { status }));

let fetchMock;

const mockApi = () => {
    fetchMock = vi.fn((url, options = {}) => {
        if (options.method === 'PUT') {
            const weekStart = url.split('/').pop();
            const body = JSON.parse(options.body);
            return json({ ...WEEKS.find((w) => w.weekStart === weekStart), days: body.days, notes: body.notes, dayNotes: body.dayNotes });
        }
        return json({ currentWeek: '2026-11-23', weeks: WEEKS });
    });
    vi.stubGlobal('fetch', fetchMock);
};

// The saves: the week and its plan; its names only when it has any, which keeps the other tests short.
const puts = () => fetchMock.mock.calls
    .filter(([, options]) => options?.method === 'PUT')
    .map(([url, options]) => {
        const { name, dayNames, ...plan } = JSON.parse(options.body);
        return [url, {
            ...plan,
            ...(name ? { name } : {}),
            ...(Object.keys(dayNames).length > 0 ? { dayNames } : {}),
        }];
    });

// The pinned "Week" column cell of a week.
const weekCell = (weekStart) => document.querySelector(`.ag-pinned-left-cols-container .ag-row[row-id="${weekStart}"] [col-id="weekStart"]`);
const dayCell = (weekStart, day) => document.querySelector(`.ag-center-cols-container .ag-row[row-id="${weekStart}"] [col-id="${day}"]`);

// A click as a browser sends it: AG Grid only starts single-click editing for a click count
// (`detail`) of 1.
const tap = (element, keys = {}) => {
    fireEvent.mouseDown(element, { detail: 1, ...keys });
    fireEvent.mouseUp(element, { detail: 1, ...keys });
    fireEvent.click(element, { detail: 1, ...keys });
};

const planDay = async (weekStart, name, miles) => {
    tap(dayCell(weekStart, name));
    fireEvent.change(await screen.findByLabelText('Run'), { target: { value: miles } });
    fireEvent.click(screen.getByRole('button', { name: 'Done' }));
};

const fillHandle = (weekStart, day) => dayCell(weekStart, day).querySelector('.strava-plan-fill');

// Starts dragging the corner of a day to a day cell. jsdom has no layout: the element under the pointer is given.
const startDrag = (weekStart, day, to, button = 0) => {
    const handle = fillHandle(weekStart, day);
    handle.setPointerCapture = vi.fn();
    document.elementFromPoint = () => to;
    fireEvent.pointerDown(handle, { button, buttons: 1 });
    fireEvent.pointerMove(handle, { buttons: 1 });
    return handle;
};

// A drag as a browser sends it: with the pointer captured, the corner is also what gets clicked.
const drag = (weekStart, day, to) => {
    const handle = startDrag(weekStart, day, to);
    fireEvent.pointerUp(handle, { button: 0 });
    tap(handle);
};

const isHighlighted = (element) => window.getComputedStyle(element).backgroundColor === 'rgba(57, 135, 229, 0.28)';

const press = (element, key, keys = { metaKey: true }) => fireEvent.keyDown(element, { key, ...keys });

// The grid's events and saves are sent a moment later.
const settle = () => act(() => new Promise((resolve) => {
    setTimeout(resolve, 50);
}));

// The weeks the chart shows.
const chartWeeks = () => PlanChart.mock.lastCall[0].weeks.map((w) => w.weekStart);

// The weeks the chart shows, by their start.
const byStart = () => Object.fromEntries(PlanChart.mock.lastCall[0].weeks.map((w) => [w.weekStart, w]));

// Answers the requests for other weeks than the first ones.
// The chart's first weeks: 10 before the current one (2026-11-23) to 15 after.
const CHART_URL = '/api/strava/plans?from=2026-09-14&weeks=26';

const mockChart = (response) => {
    const respond = fetchMock.getMockImplementation();
    fetchMock.mockImplementation((url, options) => (url === CHART_URL ? response() : respond(url, options)));
};

const importFile = () => fireEvent.change(document.querySelector('input[type="file"]'), {
    target: { files: [{ name: 'plan.csv', text: () => Promise.resolve('csv') }] },
});

// 2026-11-23 has these notes.
const withNotes = (notes) => {
    mockApi();
    const respond = fetchMock.getMockImplementation();
    fetchMock.mockImplementation((url, options) => (url === '/api/strava/plans'
        ? json({ currentWeek: '2026-11-23', weeks: [WEEKS[0], { ...WEEKS[1], notes }, WEEKS[2]] })
        : respond(url, options)));
};

// 2026-11-16 has a note on Saturday.
const withDayNote = () => {
    mockApi();
    const respond = fetchMock.getMockImplementation();
    fetchMock.mockImplementation((url, options) => (url === '/api/strava/plans'
        ? json({ currentWeek: '2026-11-23', weeks: [{ ...WEEKS[0], dayNotes: { Sat: 'Long ride' } }, WEEKS[1], WEEKS[2]] })
        : respond(url, options)));
};

const header = (colId) => document.querySelector(`.ag-header-cell[col-id="${colId}"]`);

const renderPlanner = async () => {
    render(<StravaPlanner apiUrl="/api/strava/plans" />);
    await waitFor(() => expect(weekCell('2026-11-16')).not.toBeNull());
};

describe('StravaPlanner', () => {
    beforeEach(() => {
        vi.stubGlobal('confirm', vi.fn(() => true));
    });

    it('lists the weeks newest first, with the planned relative miles', async () => {
        mockApi();
        await renderPlanner();

        const rows = [...document.querySelectorAll('.ag-pinned-left-cols-container .ag-row')];
        expect(rows.map((row) => row.getAttribute('row-id'))).toEqual(['2026-11-30', '2026-11-23', '2026-11-16']);
        // 35 miles of biking count as 10 relative miles.
        expect(dayCell('2026-11-16', 'Sat')).toHaveTextContent('10');
        expect(fetchMock).toHaveBeenCalledWith('/api/strava/plans', expect.anything());
    });

    describe('the chart', () => {
        // Before the table's weeks.
        const LOADED = [
            week('2026-11-09', { Mon: { Run: 2 } }, null, { totalMiles: 2, fiveWeekAverage: 9 }),
            week('2026-11-16', { Mon: { Run: 1 } }),
        ];

        it('shows the weeks around the current one, updated with the table', async () => {
            const plans = Object.fromEntries(LOADED.map((w) => [w.weekStart, w]));
            const range = Array.from({ length: 26 }, (_, i) => addWeeks('2026-09-14', i)).map((start) => plans[start] ?? week(start));
            mockApi();
            mockChart(() => json({ weeks: range }));
            await renderPlanner();

            // From 10 weeks before the current one to 15 after; also the weeks without data.
            await waitFor(() => expect(chartWeeks()[0]).toBe('2026-09-14'));
            expect(chartWeeks().at(-1)).toBe('2027-03-08');
            expect(fetchMock).toHaveBeenCalledWith(CHART_URL, expect.anything());
            // The table's 2026-11-16, not the one loaded for the chart, with the API's planned averages.
            expect(byStart()['2026-11-16'].days).toEqual(WEEKS[0].days);
            expect(byStart()['2026-11-16'].plannedAverage).toBe(3.4);
            expect(byStart()['2026-11-23'].plannedAverage).toBe(4);
            expect(byStart()['2026-11-30'].plannedAverage).toBeNull();

            // A save changes the averages of the week and the 4 after it: they are loaded again.
            const respond = fetchMock.getMockImplementation();
            fetchMock.mockImplementation((url, options) => (url === '/api/strava/plans?from=2026-11-30&weeks=5'
                ? json({ weeks: [week('2026-11-30', { Mon: { Run: 6 } }, null, null, 5.2), week('2026-12-07', [], null, null, null)] })
                : respond(url, options)));
            await planDay('2026-11-30', 'Mon', '6');
            await waitFor(() => expect(byStart()['2026-11-30'].plannedAverage).toBe(5.2));

            // The table: the actual average, else the planned one (grey); ± is its change from the week before.
            expect(dayCell('2026-11-16', 'average')).toHaveTextContent('12');
            expect(dayCell('2026-11-16', 'diff')).toHaveTextContent('+3'); // 12 - 9
            expect(dayCell('2026-11-16', 'average')).not.toHaveClass('has-text-grey');
            expect(dayCell('2026-11-23', 'average')).toHaveTextContent('4');
            expect(dayCell('2026-11-23', 'average')).toHaveClass('has-text-grey');
            expect(dayCell('2026-11-23', 'diff')).toHaveTextContent('-8');
            expect(dayCell('2026-11-30', 'average')).toHaveTextContent('5.2');
            expect(dayCell('2026-11-30', 'diff')).toHaveTextContent('+1.2');
        });

        it('keeps the averages of the save loaded last, whatever order they are answered in', async () => {
            mockApi();
            const respond = fetchMock.getMockImplementation();
            const answers = {};
            fetchMock.mockImplementation((url, options) => {
                const reload = url.match(/from=(2026-11-(?:16|23))&weeks=5$/);
                return reload
                    ? new Promise((resolve) => {
                        answers[reload[1]] = resolve;
                    })
                    : respond(url, options);
            });
            await renderPlanner();

            // Two weeks saved: each reloads its average and those of the 4 weeks after it.
            await planDay('2026-11-16', 'Tue', '3');
            await waitFor(() => expect(answers['2026-11-16']).toBeDefined());
            await planDay('2026-11-23', 'Tue', '3');
            await waitFor(() => expect(answers['2026-11-23']).toBeDefined());

            // The later one is answered first; the earlier one, which missed the second save, after it.
            await act(async () => answers['2026-11-23'](await json({ weeks: [week('2026-11-23', [], null, null, 7)] })));
            await act(async () => answers['2026-11-16'](await json({
                weeks: [week('2026-11-16', [], null, null, 5), week('2026-11-23', [], null, null, 2)],
            })));

            await waitFor(() => expect(byStart()['2026-11-16'].plannedAverage).toBe(5));
            expect(byStart()['2026-11-23'].plannedAverage).toBe(7);
        });

        it('shows the planned average of the current week, though it has stats', async () => {
            // The current week, in progress: 1 mile run so far.
            const weeks = [
                WEEKS[0],
                week('2026-11-23', { Wed: { Run: 4 } }, null, { totalMiles: 1, fiveWeekAverage: 3 }, 3.6),
                WEEKS[2],
            ];
            const range = Array.from({ length: 26 }, (_, i) => addWeeks('2026-09-14', i)).map((start) => week(start));
            fetchMock = vi.fn((url) => json(url === CHART_URL ? { weeks: range } : { currentWeek: '2026-11-23', weeks }));
            vi.stubGlobal('fetch', fetchMock);
            await renderPlanner();

            // The planned 3.6, not the actual 3.
            await waitFor(() => expect(dayCell('2026-11-23', 'average')).toHaveTextContent('3.6'));
            expect(dayCell('2026-11-23', 'average')).toHaveClass('has-text-grey');
            expect(dayCell('2026-11-23', 'diff')).toHaveTextContent('-8.4'); // 3.6 - 12
        });

        it('loads later weeks after the last one the chart shows, also when it is the table\'s', async () => {
            // The chart's own weeks end at 2026-11-16; the table's (WEEKS) at 2026-11-30.
            mockApi();
            mockChart(() => json({ weeks: [week('2026-11-09'), week('2026-11-16')] }));
            await renderPlanner();
            await waitFor(() => expect(chartWeeks().at(-1)).toBe('2026-11-30'));

            act(() => PlanChart.mock.lastCall[0].onNearEnd(25));

            // From the week after its own, through 30 weeks after the table's last.
            expect(fetchMock).toHaveBeenLastCalledWith('/api/strava/plans?from=2026-11-23&weeks=32', expect.anything());
        });

        it('shows the weeks of the table when the others cannot be loaded', async () => {
            mockApi();
            mockChart(() => json({ error: 'offline' }, 500));
            await renderPlanner();
            await settle();

            expect(chartWeeks()).toEqual(['2026-11-16', '2026-11-23', '2026-11-30']);
            expect(screen.queryByText('offline')).not.toBeInTheDocument();
        });

        it('loads at once with the current week of the page, without a spinner', async () => {
            mockApi();
            fetchMock.mockImplementation((url) => (url === CHART_URL ? json({ weeks: LOADED }) : new Promise(() => {})));
            const { container } = render(<StravaPlanner apiUrl="/api/strava/plans" currentWeek="2026-11-23" />);

            // From 10 weeks before the current one.
            await waitFor(() => expect(chartWeeks()).toEqual(['2026-11-09', '2026-11-16']));
            expect(container.querySelector('.fa-spin')).toBeNull();
        });
    });

    describe('the notes', () => {
        it('opens them to edit when tapped', async () => {
            const notes = 'Long run Saturday.\nRecovery week after the race, keep it easy and short.';
            withNotes(notes);
            await renderPlanner();

            fireEvent.click(dayCell('2026-11-23', 'notes'));

            const dialog = await screen.findByRole('dialog', { name: 'Notes 11.23' });
            expect(dialog).toHaveProperty('open', true);
            expect(within(dialog).getByLabelText('Week notes')).toHaveValue(notes);

            fireEvent.click(within(dialog).getByRole('button', { name: 'Close' }));
            await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
        });

        it('shows the name of a week without notes when tapped', async () => {
            mockApi();
            const respond = fetchMock.getMockImplementation();
            fetchMock.mockImplementation((url, options) => (url === '/api/strava/plans'
                ? json({ currentWeek: '2026-11-23', weeks: [WEEKS[0], { ...WEEKS[1], name: 'Taper' }, WEEKS[2]] })
                : respond(url, options)));
            await renderPlanner();

            fireEvent.click(dayCell('2026-11-23', 'notes'));

            const dialog = await screen.findByRole('dialog', { name: 'Notes 11.23' });
            expect(within(dialog).getByLabelText('Week name')).toHaveValue('Taper');
            expect(within(dialog).getByLabelText('Week notes')).toHaveValue('');
        });

        it('saves the name and notes edited in the popup', async () => {
            withNotes('Easy week');
            await renderPlanner();

            fireEvent.click(dayCell('2026-11-23', 'notes'));
            const dialog = await screen.findByRole('dialog', { name: 'Notes 11.23' });
            fireEvent.change(within(dialog).getByLabelText('Week name'), { target: { value: 'Recovery' } });
            fireEvent.change(within(dialog).getByLabelText('Week notes'), { target: { value: 'Keep it easy' } });
            fireEvent.click(within(dialog).getByRole('button', { name: 'Save' }));

            await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
            await waitFor(() => expect(puts()).toEqual([
                ['/api/strava/plans/2026-11-23', expect.objectContaining({ name: 'Recovery', notes: 'Keep it easy' })],
            ]));
            expect(dayCell('2026-11-23', 'notes')).toHaveTextContent(/^Recovery$/);
        });

        it("discards what was typed when canceled, and doesn't save unchanged notes", async () => {
            withNotes('Easy week');
            await renderPlanner();

            fireEvent.click(dayCell('2026-11-23', 'notes'));
            let dialog = await screen.findByRole('dialog', { name: 'Notes 11.23' });
            fireEvent.change(within(dialog).getByLabelText('Week notes'), { target: { value: 'Discarded' } });
            fireEvent.click(within(dialog).getByRole('button', { name: 'Cancel' }));
            await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());

            fireEvent.click(dayCell('2026-11-23', 'notes'));
            dialog = await screen.findByRole('dialog', { name: 'Notes 11.23' });
            expect(within(dialog).getByLabelText('Week notes')).toHaveValue('Easy week');
            fireEvent.click(within(dialog).getByRole('button', { name: 'Save' }));
            await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
            await settle();

            expect(puts()).toEqual([]);
        });

        it('closes with a tap outside the box', async () => {
            withNotes('Easy week');
            await renderPlanner();

            fireEvent.click(dayCell('2026-11-23', 'notes'));
            const dialog = await screen.findByRole('dialog', { name: 'Notes 11.23' });
            const notes = within(dialog).getByLabelText('Week notes');
            fireEvent.click(notes);
            expect(dialog).toHaveProperty('open', true);

            // Selecting the text, ending outside the box: stays open.
            fireEvent.pointerDown(notes);
            fireEvent.click(dialog);
            expect(dialog).toHaveProperty('open', true);

            fireEvent.pointerDown(dialog);
            fireEvent.click(dialog);
            await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
        });

        it('opens them with Enter', async () => {
            withNotes('Easy week');
            await renderPlanner();

            fireEvent.keyDown(dayCell('2026-11-23', 'notes'), { key: 'Enter' });

            const dialog = await screen.findByRole('dialog', { name: 'Notes 11.23' });
            expect(within(dialog).getByLabelText('Week notes')).toHaveValue('Easy week');
        });

        it("opens on phones with the week bar's Notes, as their column is hidden", async () => {
            const matchMedia = window.matchMedia;
            window.matchMedia = (media) => ({ ...matchMedia(media), matches: media.startsWith('(max-width') });
            try {
                withNotes('Easy week');
                await renderPlanner();
                expect(dayCell('2026-11-23', 'notes')).toBeNull();

                tap(weekCell('2026-11-23'));
                fireEvent.click(await screen.findByRole('button', { name: 'Notes' }));

                const dialog = await screen.findByRole('dialog', { name: 'Notes 11.23' });
                expect(within(dialog).getByLabelText('Week notes')).toHaveValue('Easy week');
            } finally {
                window.matchMedia = matchMedia;
            }
        });

        it("opens with the title of the week's bar", async () => {
            withNotes('Easy week');
            await renderPlanner();

            tap(weekCell('2026-11-23'));
            fireEvent.click(await screen.findByRole('button', { name: 'Week of 11.23' }));

            const dialog = await screen.findByRole('dialog', { name: 'Notes 11.23' });
            expect(within(dialog).getByLabelText('Week notes')).toHaveValue('Easy week');
        });

        it('adds them to a week without any', async () => {
            withNotes('Easy week');
            await renderPlanner();

            fireEvent.click(dayCell('2026-11-30', 'notes'));

            const dialog = await screen.findByRole('dialog', { name: 'Notes 11.30' });
            expect(within(dialog).getByLabelText('Week name')).toHaveValue('');
        });
    });

    it('heads the average 5 wk avg, on tablets 5 wk x̄', async () => {
        mockApi();
        await renderPlanner();
        expect(header('average')).toHaveTextContent('5 wk avg');
        cleanup();

        const matchMedia = window.matchMedia;
        window.matchMedia = (media) => ({ ...matchMedia(media), matches: media === '(max-width: 1023px)' });
        try {
            mockApi();
            await renderPlanner();
            expect(header('average')).toHaveTextContent('5 wk x̄');
        } finally {
            window.matchMedia = matchMedia;
        }
    });

    it('plans a day in the popup and saves the week', async () => {
        mockApi();
        await renderPlanner();

        tap(dayCell('2026-11-30', 'Tue'));
        fireEvent.change(await screen.findByLabelText('Swim'), { target: { value: '1.5' } });
        fireEvent.click(screen.getByRole('button', { name: 'Done' }));

        await waitFor(() => expect(puts()).toEqual([
            ['/api/strava/plans/2026-11-30', { days: { Tue: { Swim: 1.5 } }, notes: null, dayNotes: {} }],
        ]));
        await waitFor(() => expect(dayCell('2026-11-30', 'Tue')).toHaveTextContent('6'));
    });

    it('names a day in the popup', async () => {
        mockApi();
        await renderPlanner();

        tap(dayCell('2026-11-30', 'Tue'));
        fireEvent.change(await screen.findByLabelText('Day name'), { target: { value: 'FTP Ride 1hr & Legs' } });
        fireEvent.change(screen.getByLabelText('Bike'), { target: { value: '35' } });
        fireEvent.click(screen.getByRole('button', { name: 'Done' }));

        await waitFor(() => expect(puts()).toEqual([
            ['/api/strava/plans/2026-11-30', {
                days: { Tue: { Bike: 35 } },
                notes: null,
                dayNotes: {},
                dayNames: { Tue: 'FTP Ride 1hr & Legs' },
            }],
        ]));
    });

    it('shows the names of the week and its days', async () => {
        mockApi();
        const respond = fetchMock.getMockImplementation();
        fetchMock.mockImplementation((url, options) => (url === '/api/strava/plans'
            ? json({
                currentWeek: '2026-11-23',
                weeks: [
                    { ...WEEKS[0], name: 'FTP build phase 1 week 4', notes: 'Build', dayNames: { Sat: 'Endurance ride' } },
                    WEEKS[1],
                    WEEKS[2],
                ],
            })
            : respond(url, options)));
        await renderPlanner();

        // The name only; tapping it shows the notes too.
        expect(dayCell('2026-11-16', 'notes')).toHaveTextContent(/^FTP build phase 1 week 4$/);
        fireEvent.click(dayCell('2026-11-16', 'notes'));
        const dialog = await screen.findByRole('dialog', { name: 'Notes 11.16' });
        expect(within(dialog).getByLabelText('Week name')).toHaveValue('FTP build phase 1 week 4');
        expect(within(dialog).getByLabelText('Week notes')).toHaveValue('Build');
        fireEvent.click(within(dialog).getByRole('button', { name: 'Close' }));
        await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());

        // Kept when the day is edited.
        tap(dayCell('2026-11-16', 'Mon'));
        fireEvent.change(await screen.findByLabelText('Run'), { target: { value: '6' } });
        fireEvent.click(screen.getByRole('button', { name: 'Done' }));
        await waitFor(() => expect(puts()).toEqual([
            ['/api/strava/plans/2026-11-16', {
                days: { Mon: { Run: 6 }, Sat: { Bike: 35 } },
                notes: 'Build',
                dayNotes: {},
                name: 'FTP build phase 1 week 4',
                dayNames: { Sat: 'Endurance ride' },
            }],
        ]));
    });

    it('adds notes to a day in the popup', async () => {
        mockApi();
        await renderPlanner();

        tap(dayCell('2026-11-30', 'Tue'));
        const notes = await screen.findByLabelText('Day notes');
        fireEvent.change(notes, { target: { value: 'FTP ride: 6–8 × 5 min at 90–100% of FTP' } });
        fireEvent.change(screen.getByLabelText('Bike'), { target: { value: '20' } });
        // Enter adds a line to the notes instead of closing the popup.
        fireEvent.keyDown(notes, { key: 'Enter' });
        expect(screen.getByLabelText('Day notes')).toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: 'Done' }));

        await waitFor(() => expect(puts()).toEqual([
            ['/api/strava/plans/2026-11-30', {
                days: { Tue: { Bike: 20 } },
                notes: null,
                dayNotes: { Tue: 'FTP ride: 6–8 × 5 min at 90–100% of FTP' },
            }],
        ]));
        await waitFor(() => expect(dayCell('2026-11-30', 'Tue').querySelector('[aria-label="Has notes"]')).not.toBeNull());
    });

    it('shows the notes of a day without miles', async () => {
        fetchMock = vi.fn(() => json({
            currentWeek: '2026-11-23',
            weeks: [WEEKS[0], WEEKS[1], { ...WEEKS[2], dayNotes: { Fri: 'Rest, stretch' } }],
        }));
        vi.stubGlobal('fetch', fetchMock);
        await renderPlanner();

        expect(dayCell('2026-11-30', 'Fri').querySelector('[aria-label="Has notes"]')).not.toBeNull();
        expect(dayCell('2026-11-30', 'Fri').querySelector('.strava-plan-fill')).toBeNull();
    });

    it('restores the week when saving fails', async () => {
        mockApi();
        await renderPlanner();
        fetchMock.mockImplementation((url, options = {}) => (options.method === 'PUT'
            ? json({ error: 'Run miles on Tue must be between 0 and 300.' }, 422)
            : json({ currentWeek: '2026-11-23', weeks: WEEKS })));

        tap(dayCell('2026-11-30', 'Tue'));
        fireEvent.change(await screen.findByLabelText('Run'), { target: { value: '5' } });
        fireEvent.click(screen.getByRole('button', { name: 'Done' }));

        expect(await screen.findByText('Run miles on Tue must be between 0 and 300.')).toBeInTheDocument();
        await waitFor(() => expect(dayCell('2026-11-30', 'Tue').textContent.trim()).toBe(''));
    });

    it('restores the last confirmed week when several saves fail', async () => {
        mockApi();
        await renderPlanner();
        const rejects = [];
        fetchMock.mockImplementation(() => new Promise((resolve, reject) => {
            rejects.push(() => reject(new Error('offline')));
        }));

        await planDay('2026-11-30', 'Mon', '3');
        await planDay('2026-11-30', 'Tue', '4');
        await waitFor(() => expect(dayCell('2026-11-30', 'Tue')).toHaveTextContent('4'));
        rejects[0]();
        await waitFor(() => expect(rejects).toHaveLength(2));
        rejects[1]();

        await waitFor(() => expect(dayCell('2026-11-30', 'Tue').textContent.trim()).toBe(''));
        expect(dayCell('2026-11-30', 'Mon').textContent.trim()).toBe('');
        expect(screen.getByText('offline')).toBeInTheDocument();
    });

    it("sends what was typed, so the server can reject a typo", async () => {
        mockApi();
        await renderPlanner();

        await planDay('2026-11-30', 'Mon', '500');
        await waitFor(() => expect(puts()).toEqual([
            ['/api/strava/plans/2026-11-30', { days: { Mon: { Run: 500 } }, notes: null, dayNotes: {} }],
        ]));
    });

    it('imports after the pending saves, then reloads the weeks', async () => {
        mockApi();
        await renderPlanner();
        const respond = fetchMock.getMockImplementation();
        let releaseSave;
        const imported = [WEEKS[0], WEEKS[1], week('2026-11-30', { Sun: { Run: 20 } })];
        fetchMock.mockImplementation((url, options = {}) => {
            if (options.method === 'PUT') {
                return new Promise((resolve) => {
                    releaseSave = () => resolve(respond(url, options));
                });
            }
            return options.method === 'POST' ? json({ imported: 1 }) : json({ weeks: imported });
        });
        const posts = () => fetchMock.mock.calls.filter(([, options]) => options?.method === 'POST');

        await planDay('2026-11-30', 'Mon', '3');
        await waitFor(() => expect(puts()).toHaveLength(1));
        importFile();
        await settle();
        expect(posts()).toHaveLength(0);

        releaseSave();
        expect(await screen.findByText('Imported 1 week.')).toBeInTheDocument();
        expect(posts()).toHaveLength(1);
        expect(fetchMock.mock.calls.map(([url]) => url)).toContain('/api/strava/plans?from=2026-11-16&weeks=3');
        // The chart's weeks too: before the import, and the weeks it had loaded (here the 3 of the table) after.
        expect(fetchMock.mock.calls.filter(([url]) => url === CHART_URL)).toHaveLength(1);
        await waitFor(() => expect(fetchMock.mock.calls.filter(([url]) => url === '/api/strava/plans?from=2026-11-16&weeks=3')).toHaveLength(2));
        await waitFor(() => expect(dayCell('2026-11-30', 'Sun')).toHaveTextContent('20'));
        expect(dayCell('2026-11-30', 'Mon').textContent.trim()).toBe('');
    });

    it('says when only reloading after an import failed', async () => {
        mockApi();
        await renderPlanner();
        fetchMock.mockImplementation((url, options = {}) => (options.method === 'POST'
            ? json({ imported: 1 })
            : json({ error: 'offline' }, 500)));

        importFile();
        expect(await screen.findByText('Imported, but the weeks could not be reloaded: offline')).toBeInTheDocument();
    });

    it('loads later and earlier weeks', async () => {
        mockApi();
        await renderPlanner();
        fetchMock.mockImplementation(() => json({ weeks: [] }));

        fireEvent.click(screen.getByRole('button', { name: 'Later weeks' }));
        // An import would reload the weeks while others are being loaded.
        expect(screen.getByRole('button', { name: 'Import' })).toBeDisabled();
        await waitFor(() => expect(fetchMock.mock.lastCall[0]).toBe('/api/strava/plans?from=2026-12-07&weeks=8'));
        await waitFor(() => expect(screen.getByRole('button', { name: 'Load more' })).toBeEnabled());
        fireEvent.click(screen.getByRole('button', { name: 'Load more' }));
        await waitFor(() => expect(fetchMock.mock.lastCall[0]).toBe('/api/strava/plans?from=2026-09-21&weeks=8'));
    });

    it('saves edits of the same week in order', async () => {
        mockApi();
        await renderPlanner();
        // The first save is slow: the second must wait for it.
        let releaseFirst;
        const respond = fetchMock.getMockImplementation();
        fetchMock.mockImplementation((url, options = {}) => {
            if (options.method === 'PUT' && !releaseFirst) {
                return new Promise((resolve) => {
                    releaseFirst = () => resolve(respond(url, options));
                });
            }
            return respond(url, options);
        });

        tap(dayCell('2026-11-30', 'Mon'));
        fireEvent.change(await screen.findByLabelText('Run'), { target: { value: '3' } });
        fireEvent.click(screen.getByRole('button', { name: 'Done' }));
        tap(dayCell('2026-11-30', 'Tue'));
        fireEvent.change(await screen.findByLabelText('Run'), { target: { value: '4' } });
        fireEvent.click(screen.getByRole('button', { name: 'Done' }));

        // Both edits show at once; only the first save has been sent.
        await waitFor(() => expect(dayCell('2026-11-30', 'Tue')).toHaveTextContent('4'));
        expect(dayCell('2026-11-30', 'Mon')).toHaveTextContent('3');
        expect(puts()).toHaveLength(1);

        releaseFirst();
        await waitFor(() => expect(puts()).toHaveLength(2));
        expect(puts()[1]).toEqual(['/api/strava/plans/2026-11-30', { days: { Mon: { Run: 3 }, Tue: { Run: 4 } }, notes: null, dayNotes: {} }]);
    });

    it('planning a day selects nothing, so another week can be copied next', async () => {
        mockApi();
        await renderPlanner();

        tap(dayCell('2026-11-30', 'Tue'));
        fireEvent.change(await screen.findByLabelText('Run'), { target: { value: '4' } });
        fireEvent.click(screen.getByRole('button', { name: 'Done' }));
        await waitFor(() => expect(puts()).toHaveLength(1));
        expect(document.querySelector('.strava-plan-actions')).toBeNull();

        tap(weekCell('2026-11-16'));
        expect(await screen.findByRole('button', { name: 'Copy' })).toBeEnabled();
    });

    it('copies a week and pastes it into several weeks', async () => {
        mockApi();
        await renderPlanner();

        tap(weekCell('2026-11-16'));
        fireEvent.click(await screen.findByRole('button', { name: 'Copy' }));
        // Copy clears the selection: the weeks tapped next are the paste targets.
        expect(screen.queryByRole('button', { name: 'Paste' })).not.toBeInTheDocument();

        tap(weekCell('2026-11-23'));
        await screen.findByText('Week of 11.23');
        tap(weekCell('2026-11-30'));
        const bar = (await screen.findByText('2 weeks selected')).closest('.strava-plan-actions');
        fireEvent.click(within(bar).getByRole('button', { name: 'Paste' }));

        // Only 11.23 has a plan to replace.
        expect(window.confirm).toHaveBeenCalledWith('Replace the plan of 11.23 with 11.16?');
        await waitFor(() => expect(puts()).toHaveLength(2));
        expect(puts()).toEqual(expect.arrayContaining([
            ['/api/strava/plans/2026-11-23', { days: WEEKS[0].days, notes: null, dayNotes: {} }],
            ['/api/strava/plans/2026-11-30', { days: WEEKS[0].days, notes: null, dayNotes: {} }],
        ]));
        expect(await screen.findByText('Pasted 11.16 into 11.30, 11.23.')).toBeInTheDocument();
    });

    it('copies and pastes with Ctrl/⌘+C and Ctrl/⌘+V', async () => {
        mockApi();
        await renderPlanner();
        const copied = { days: WEEKS[0].days, notes: null, dayNotes: {} };

        // Onto the focused week.
        fireEvent.keyDown(weekCell('2026-11-16'), { key: 'c', ctrlKey: true });
        await screen.findByText(/Copied 11.16/);
        fireEvent.keyDown(weekCell('2026-11-30'), { key: 'v', metaKey: true });
        await waitFor(() => expect(puts()).toEqual([['/api/strava/plans/2026-11-30', copied]]));

        // Into every selected week.
        tap(weekCell('2026-11-23'));
        await screen.findByText('Week of 11.23');
        tap(weekCell('2026-11-30'));
        await screen.findByText('2 weeks selected');
        fireEvent.keyDown(weekCell('2026-11-30'), { key: 'v', ctrlKey: true });
        await waitFor(() => expect(puts()).toHaveLength(3));
        expect(puts().slice(1)).toEqual([
            ['/api/strava/plans/2026-11-30', copied],
            ['/api/strava/plans/2026-11-23', copied],
        ]);
    });

    describe('the notes of the days', () => {
        it('are pasted with their week', async () => {
            withDayNote();
            await renderPlanner();

            fireEvent.keyDown(weekCell('2026-11-16'), { key: 'c', ctrlKey: true });
            await screen.findByText(/Copied 11.16/);
            fireEvent.keyDown(weekCell('2026-11-30'), { key: 'v', ctrlKey: true });

            await waitFor(() => expect(puts()).toEqual([
                ['/api/strava/plans/2026-11-30', { days: WEEKS[0].days, notes: null, dayNotes: { Sat: 'Long ride' } }],
            ]));
        });

        it('are pasted with their day', async () => {
            withDayNote();
            await renderPlanner();

            fireEvent.keyDown(dayCell('2026-11-16', 'Sat'), { key: 'c', metaKey: true });
            await screen.findByText(/^Copied Sat 11.16/);
            fireEvent.keyDown(dayCell('2026-11-30', 'Sat'), { key: 'v', metaKey: true });

            await waitFor(() => expect(puts()).toEqual([
                ['/api/strava/plans/2026-11-30', { days: { Sat: { Bike: 35 } }, notes: null, dayNotes: { Sat: 'Long ride' } }],
            ]));
        });

        it('are cleared with their week', async () => {
            withDayNote();
            await renderPlanner();

            tap(weekCell('2026-11-16'));
            fireEvent.click(await screen.findByRole('button', { name: 'Clear' }));

            expect(window.confirm).toHaveBeenCalledWith('Clear the plan of 11.16?');
            await waitFor(() => expect(puts()).toEqual([
                ['/api/strava/plans/2026-11-16', { days: {}, notes: null, dayNotes: {} }],
            ]));
        });

        it('make a week without miles a plan to copy and clear', async () => {
            mockApi();
            const respond = fetchMock.getMockImplementation();
            fetchMock.mockImplementation((url, options) => (url === '/api/strava/plans'
                ? json({ currentWeek: '2026-11-23', weeks: [WEEKS[0], WEEKS[1], { ...WEEKS[2], dayNotes: { Fri: 'Rest' } }] })
                : respond(url, options)));
            await renderPlanner();

            tap(weekCell('2026-11-30'));
            expect(await screen.findByRole('button', { name: 'Clear' })).toBeEnabled();
            expect(screen.getByRole('button', { name: 'Copy' })).toBeEnabled();
        });
    });

    it("doesn't paste when the replacement isn't confirmed", async () => {
        mockApi();
        await renderPlanner();
        window.confirm.mockReturnValue(false);

        tap(weekCell('2026-11-16'));
        fireEvent.click(await screen.findByRole('button', { name: 'Copy' }));
        tap(weekCell('2026-11-23'));
        fireEvent.click(await screen.findByRole('button', { name: 'Paste' }));

        await settle();
        expect(window.confirm).toHaveBeenCalled();
        expect(puts()).toEqual([]);
    });

    it('copies a day to the weeks its corner is dragged over', async () => {
        mockApi();
        await renderPlanner();

        drag('2026-11-16', 'Sat', dayCell('2026-11-30', 'Sat'));

        await waitFor(() => expect(puts()).toHaveLength(2));
        // The other days of the weeks stay; nothing planned was replaced.
        expect(puts()).toEqual(expect.arrayContaining([
            ['/api/strava/plans/2026-11-23', { days: { Wed: { Run: 4 }, Sat: { Bike: 35 } }, notes: null, dayNotes: {} }],
            ['/api/strava/plans/2026-11-30', { days: { Sat: { Bike: 35 } }, notes: null, dayNotes: {} }],
        ]));
        expect(window.confirm).not.toHaveBeenCalled();
        expect(await screen.findByText('Copied Sat 11.16 to Sat 11.30, Sat 11.23.')).toBeInTheDocument();
        // No popup opened.
        expect(screen.queryByLabelText('Run')).not.toBeInTheDocument();
    });

    it('drags down too, and asks before replacing a planned day', async () => {
        mockApi();
        await renderPlanner();
        await planDay('2026-11-30', 'Mon', '3');
        await waitFor(() => expect(puts()).toHaveLength(1));
        await waitFor(() => expect(fillHandle('2026-11-30', 'Mon')).not.toBeNull());
        window.confirm.mockReturnValueOnce(false);

        drag('2026-11-30', 'Mon', dayCell('2026-11-16', 'Mon'));
        expect(window.confirm).toHaveBeenCalledWith('Replace Mon 11.16 with Mon 11.30?');
        await settle();
        expect(puts()).toHaveLength(1);

        drag('2026-11-30', 'Mon', dayCell('2026-11-16', 'Mon'));
        await waitFor(() => expect(puts()).toHaveLength(3));
        expect(puts().slice(1)).toEqual(expect.arrayContaining([
            ['/api/strava/plans/2026-11-23', { days: { Wed: { Run: 4 }, Mon: { Run: 3 } }, notes: null, dayNotes: {} }],
            ['/api/strava/plans/2026-11-16', { days: { Mon: { Run: 3 }, Sat: { Bike: 35 } }, notes: null, dayNotes: {} }],
        ]));
    });

    it('copies a day and pastes it into the days selected with Ctrl/⌘+click', async () => {
        mockApi();
        await renderPlanner();

        tap(dayCell('2026-11-16', 'Sat'), { metaKey: true });
        fireEvent.keyDown(dayCell('2026-11-16', 'Sat'), { key: 'c', metaKey: true });
        await screen.findByText(/^Copied Sat 11.16/);

        tap(dayCell('2026-11-30', 'Sat'), { metaKey: true });
        tap(dayCell('2026-11-30', 'Sun'), { ctrlKey: true });
        // Unselected again: it keeps the focus, but isn't pasted into.
        tap(dayCell('2026-11-23', 'Wed'), { metaKey: true });
        tap(dayCell('2026-11-23', 'Wed'), { metaKey: true });
        fireEvent.keyDown(dayCell('2026-11-23', 'Wed'), { key: 'v', metaKey: true });

        // Both days of the week in one save.
        await waitFor(() => expect(puts()).toEqual([
            ['/api/strava/plans/2026-11-30', { days: { Sat: { Bike: 35 }, Sun: { Bike: 35 } }, notes: null, dayNotes: {} }],
        ]));
        expect(window.confirm).not.toHaveBeenCalled();
        expect(screen.queryByLabelText('Run')).not.toBeInTheDocument();
        expect(document.querySelector('.strava-plan-actions')).toBeNull();
    });

    it('selects a range of days with Shift+click, from the copied day', async () => {
        mockApi();
        await renderPlanner();

        tap(dayCell('2026-11-16', 'Sat'), { metaKey: true });
        fireEvent.keyDown(dayCell('2026-11-16', 'Sat'), { key: 'c', ctrlKey: true });
        tap(dayCell('2026-11-30', 'Sat'), { shiftKey: true });
        fireEvent.keyDown(dayCell('2026-11-30', 'Sat'), { key: 'v', ctrlKey: true });

        // The copied day is in the range, but doesn't change.
        await waitFor(() => expect(puts()).toHaveLength(2));
        expect(puts()).toEqual(expect.arrayContaining([
            ['/api/strava/plans/2026-11-23', { days: { Wed: { Run: 4 }, Sat: { Bike: 35 } }, notes: null, dayNotes: {} }],
            ['/api/strava/plans/2026-11-30', { days: { Sat: { Bike: 35 } }, notes: null, dayNotes: {} }],
        ]));
    });

    it('pastes a day into the focused day when none are selected', async () => {
        mockApi();
        await renderPlanner();

        tap(dayCell('2026-11-16', 'Sat'), { metaKey: true });
        fireEvent.keyDown(dayCell('2026-11-16', 'Sat'), { key: 'c', metaKey: true });
        fireEvent.keyDown(dayCell('2026-11-23', 'Wed'), { key: 'v', metaKey: true });

        await waitFor(() => expect(window.confirm).toHaveBeenCalledWith('Replace Wed 11.23 with Sat 11.16?'));
        await waitFor(() => expect(puts()).toEqual([
            ['/api/strava/plans/2026-11-23', { days: { Wed: { Bike: 35 } }, notes: null, dayNotes: {} }],
        ]));
    });

    it('pastes what was copied last, a day or a week', async () => {
        mockApi();
        await renderPlanner();

        tap(dayCell('2026-11-16', 'Sat'), { metaKey: true });
        fireEvent.keyDown(dayCell('2026-11-16', 'Sat'), { key: 'c', metaKey: true });
        fireEvent.keyDown(weekCell('2026-11-16'), { key: 'c', metaKey: true });
        await screen.findByText(/^Copied 11.16/);
        fireEvent.keyDown(dayCell('2026-11-30', 'Tue'), { key: 'v', metaKey: true });
        await waitFor(() => expect(puts()).toEqual([
            ['/api/strava/plans/2026-11-30', { days: WEEKS[0].days, notes: null, dayNotes: {} }],
        ]));
    });

    it('saves an open popup when days are selected', async () => {
        mockApi();
        await renderPlanner();

        tap(dayCell('2026-11-30', 'Mon'));
        fireEvent.change(await screen.findByLabelText('Run'), { target: { value: '3' } });
        tap(dayCell('2026-11-23', 'Mon'), { metaKey: true });

        await waitFor(() => expect(puts()).toEqual([
            ['/api/strava/plans/2026-11-30', { days: { Mon: { Run: 3 } }, notes: null, dayNotes: {} }],
        ]));
        await waitFor(() => expect(screen.queryByLabelText('Run')).not.toBeInTheDocument());
    });

    it('Escape unselects the days and forgets what was copied', async () => {
        mockApi();
        await renderPlanner();

        tap(dayCell('2026-11-16', 'Sat'), { metaKey: true });
        press(dayCell('2026-11-16', 'Sat'), 'c');
        tap(dayCell('2026-11-30', 'Sat'), { metaKey: true });
        await settle();
        expect(isHighlighted(dayCell('2026-11-30', 'Sat'))).toBe(true);

        press(dayCell('2026-11-30', 'Sat'), 'Escape', {});
        press(dayCell('2026-11-30', 'Sat'), 'v');
        await settle();
        expect(isHighlighted(dayCell('2026-11-30', 'Sat'))).toBe(false);
        expect(screen.queryByText(/^Copied/)).not.toBeInTheDocument();

        // A copied week too.
        press(weekCell('2026-11-16'), 'c');
        press(weekCell('2026-11-16'), 'Escape', {});
        press(weekCell('2026-11-30'), 'v');
        await settle();
        expect(puts()).toEqual([]);
    });

    it('a plain click on a day unselects the days', async () => {
        mockApi();
        await renderPlanner();

        tap(dayCell('2026-11-30', 'Sat'), { metaKey: true });
        await settle();
        // Not the corner of a day.
        tap(fillHandle('2026-11-16', 'Sat'));
        await settle();
        expect(isHighlighted(dayCell('2026-11-30', 'Sat'))).toBe(true);
        expect(screen.queryByLabelText('Run')).not.toBeInTheDocument();

        tap(dayCell('2026-11-23', 'Mon'));
        await screen.findByLabelText('Run');
        expect(isHighlighted(dayCell('2026-11-30', 'Sat'))).toBe(false);
    });

    it("doesn't copy an empty day", async () => {
        mockApi();
        await renderPlanner();

        press(weekCell('2026-11-16'), 'c');
        press(dayCell('2026-11-30', 'Sat'), 'c');
        expect(await screen.findByText('Nothing is planned on Sat 11.30 to copy.')).toBeInTheDocument();

        // The copied week is kept.
        press(weekCell('2026-11-30'), 'v');
        await waitFor(() => expect(puts()).toEqual([
            ['/api/strava/plans/2026-11-30', { days: WEEKS[0].days, notes: null, dayNotes: {} }],
        ]));
    });

    it('copies and pastes only with Ctrl/⌘ alone, and once while held down', async () => {
        mockApi();
        await renderPlanner();

        press(weekCell('2026-11-16'), 'C', { ctrlKey: true, shiftKey: true });
        press(weekCell('2026-11-16'), 'c', { metaKey: true, altKey: true });
        press(weekCell('2026-11-30'), 'v');
        await settle();
        expect(puts()).toEqual([]);

        press(weekCell('2026-11-16'), 'c');
        press(weekCell('2026-11-30'), 'v', { metaKey: true, repeat: true });
        await settle();
        expect(puts()).toEqual([]);
    });

    it('leaves the keys alone while a popup is open', async () => {
        mockApi();
        await renderPlanner();

        press(weekCell('2026-11-16'), 'c');
        await screen.findByText(/^Copied 11.16/);
        tap(dayCell('2026-11-30', 'Mon'));
        await screen.findByLabelText('Run');
        press(dayCell('2026-11-30', 'Mon'), 'v');
        await settle();
        expect(puts()).toEqual([]);
    });

    it('pastes the week that was just copied into the weeks that were just selected', async () => {
        mockApi();
        await renderPlanner();
        press(weekCell('2026-11-23'), 'c');
        await screen.findByText(/^Copied 11.23/);

        // All at once: the grid still has the handlers of the render before.
        press(weekCell('2026-11-16'), 'c');
        tap(weekCell('2026-11-23'));
        tap(weekCell('2026-11-30'));
        press(weekCell('2026-11-30'), 'v');

        await waitFor(() => expect(puts()).toHaveLength(2));
        expect(puts()).toEqual(expect.arrayContaining([
            ['/api/strava/plans/2026-11-23', { days: WEEKS[0].days, notes: null, dayNotes: {} }],
            ['/api/strava/plans/2026-11-30', { days: WEEKS[0].days, notes: null, dayNotes: {} }],
        ]));
    });

    it('pastes a copied week into the weeks of the selected days', async () => {
        mockApi();
        await renderPlanner();

        press(weekCell('2026-11-16'), 'c');
        tap(dayCell('2026-11-30', 'Sat'), { metaKey: true });
        tap(dayCell('2026-11-30', 'Sun'), { metaKey: true });
        tap(dayCell('2026-11-23', 'Mon'), { metaKey: true });
        press(dayCell('2026-11-23', 'Mon'), 'v');

        await waitFor(() => expect(puts()).toHaveLength(2));
        expect(window.confirm).toHaveBeenCalledWith('Replace the plan of 11.23 with 11.16?');
        expect(puts()).toEqual(expect.arrayContaining([
            ['/api/strava/plans/2026-11-23', { days: WEEKS[0].days, notes: null, dayNotes: {} }],
            ['/api/strava/plans/2026-11-30', { days: WEEKS[0].days, notes: null, dayNotes: {} }],
        ]));
    });

    it.each([
        ['Escape', () => fireEvent.keyDown(document.body, { key: 'Escape' })],
        ['pointercancel', (handle) => fireEvent.pointerCancel(handle)],
        // When the corner is removed, the document gets it.
        ['the corner disappearing', () => fireEvent.lostPointerCapture(document)],
        ['the button not being down anymore', (handle) => fireEvent.pointerMove(handle, { buttons: 0 })],
    ])('%s cancels the drag', async (name, cancel) => {
        mockApi();
        await renderPlanner();

        const handle = startDrag('2026-11-16', 'Sat', dayCell('2026-11-30', 'Sat'));
        expect(isHighlighted(dayCell('2026-11-23', 'Sat'))).toBe(true);
        cancel(handle);
        expect(isHighlighted(dayCell('2026-11-23', 'Sat'))).toBe(false);
        fireEvent.pointerMove(handle, { buttons: 1 });
        fireEvent.pointerUp(handle, { button: 0 });
        await settle();
        expect(puts()).toEqual([]);
    });

    it('drags only with the main button', async () => {
        mockApi();
        await renderPlanner();

        const handle = startDrag('2026-11-16', 'Sat', dayCell('2026-11-30', 'Sat'), 2);
        fireEvent.pointerUp(handle, { button: 2 });
        await settle();
        expect(puts()).toEqual([]);
    });

    it('saves an open popup when a drag starts, and drags what was typed', async () => {
        mockApi();
        await renderPlanner();

        tap(dayCell('2026-11-16', 'Mon'));
        fireEvent.change(await screen.findByLabelText('Run'), { target: { value: '8' } });
        const handle = startDrag('2026-11-16', 'Mon', dayCell('2026-11-23', 'Mon'));
        // The popup is saved a moment later, during the drag.
        await settle();
        fireEvent.pointerUp(handle, { button: 0 });

        await waitFor(() => expect(puts()).toHaveLength(2));
        expect(puts()).toEqual(expect.arrayContaining([
            ['/api/strava/plans/2026-11-16', { days: { Mon: { Run: 8 }, Sat: { Bike: 35 } }, notes: null, dayNotes: {} }],
            ['/api/strava/plans/2026-11-23', { days: { Wed: { Run: 4 }, Mon: { Run: 8 } }, notes: null, dayNotes: {} }],
        ]));
        await waitFor(() => expect(screen.queryByLabelText('Run')).not.toBeInTheDocument());
    });

    it("doesn't clear days with a day that was just cleared", async () => {
        mockApi();
        await renderPlanner();

        // 11.23 Wed is planned, 11.16 Wed as well after this.
        await planDay('2026-11-16', 'Wed', '2');
        await waitFor(() => expect(fillHandle('2026-11-16', 'Wed')).not.toBeNull());
        tap(dayCell('2026-11-16', 'Wed'));
        fireEvent.change(await screen.findByLabelText('Run'), { target: { value: '' } });
        startDrag('2026-11-16', 'Wed', dayCell('2026-11-23', 'Wed'));
        // The popup is saved a moment later, during the drag. The corner is gone then.
        await settle();
        fireEvent.pointerUp(dayCell('2026-11-23', 'Wed'), { button: 0 });
        await settle();

        expect(window.confirm).not.toHaveBeenCalled();
        expect(puts().filter(([url]) => url.endsWith('2026-11-23'))).toEqual([]);
    });

    it('exports the weeks shown', async () => {
        mockApi();
        await renderPlanner();

        expect(screen.getByRole('link', { name: 'Export' }))
            .toHaveAttribute('href', '/api/strava/plans.csv?from=2026-11-16&weeks=3');
    });

    it('links to the example import', async () => {
        mockApi();
        await renderPlanner();

        expect(screen.getByRole('link', { name: 'Example import' }))
            .toHaveAttribute('href', '/api/strava/plans/example.csv');
    });
});
