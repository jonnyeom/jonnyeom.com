import { act, render, waitFor } from '@testing-library/react';
import React from 'react';
import { describe, expect, it, vi } from 'vitest';
import PlanChart from '../components/PlanChart.jsx';
import StravaChart from './StravaChart.jsx';

// Chart.js needs a real canvas, which jsdom doesn't have.
vi.mock('../components/PlanChart.jsx', () => ({ default: vi.fn(() => null) }));

const API = '/api/strava/plans';
// 10 weeks before 2026-11-23 to 15 after, and the 4 before those for the averages.
const FIRST = `${API}?from=2026-08-17&weeks=30`;

const json = (body, status = 200) => Promise.resolve(new Response(JSON.stringify(body), { status }));
const weeks = (...starts) => ({ weeks: starts.map((weekStart) => ({ weekStart, days: [], actual: { totalMiles: 5, fiveWeekAverage: 5 } })) });

// The weeks the chart shows.
const chartWeeks = () => PlanChart.mock.lastCall[0].weeks.map((week) => week.weekStart);

const refreshed = () => act(() => {
    window.dispatchEvent(new CustomEvent('strava:refreshed'));
});

describe('StravaChart', () => {
    it('shows the weeks around the current one, the planned miles as "Plan"', async () => {
        const fetchMock = vi.fn(() => json(weeks('2026-11-16', '2026-11-23')));
        vi.stubGlobal('fetch', fetchMock);

        render(<StravaChart apiUrl={API} currentWeek="2026-11-23" />);

        expect(PlanChart.mock.lastCall[0]).toMatchObject({ weeks: [], currentWeek: '2026-11-23', planLabel: 'Plan' });
        await waitFor(() => expect(chartWeeks()).toEqual(['2026-11-16', '2026-11-23']));
        expect(fetchMock).toHaveBeenCalledWith(FIRST, expect.anything());
    });

    it('hides the 4 weeks loaded before the first one shown (only for the averages)', async () => {
        vi.stubGlobal('fetch', vi.fn(() => json(weeks('2026-09-07', '2026-09-14', '2026-09-21'))));
        render(<StravaChart apiUrl={API} currentWeek="2026-11-23" />);

        await waitFor(() => expect(chartWeeks()).toEqual(['2026-09-14', '2026-09-21']));
    });

    it('loads 30 weeks more before or after when the chart reaches its first or last weeks', async () => {
        const fetchMock = vi.fn((url) => {
            if (url === FIRST) {
                return json(weeks('2026-09-14', '2026-09-21'));
            }
            return url.includes('from=2026-01-19')
                ? json(weeks('2026-02-16', '2026-02-23'))
                : json(weeks('2026-09-28'));
        });
        vi.stubGlobal('fetch', fetchMock);
        render(<StravaChart apiUrl={API} currentWeek="2026-11-23" />);
        await waitFor(() => expect(chartWeeks()).toEqual(['2026-09-14', '2026-09-21']));

        // 25 weeks in view: 30 more (and the 4 before them, for the averages).
        act(() => PlanChart.mock.lastCall[0].onNearStart(25));
        // Once at a time.
        act(() => PlanChart.mock.lastCall[0].onNearStart(25));
        await waitFor(() => expect(chartWeeks()).toEqual(['2026-02-16', '2026-02-23', '2026-09-14', '2026-09-21']));
        expect(fetchMock).toHaveBeenCalledWith(`${API}?from=2026-01-19&weeks=30`, expect.anything());
        expect(fetchMock).toHaveBeenCalledTimes(2);

        act(() => PlanChart.mock.lastCall[0].onNearEnd(25));
        await waitFor(() => expect(chartWeeks().at(-1)).toBe('2026-09-28'));
        expect(fetchMock).toHaveBeenCalledWith(`${API}?from=2026-09-28&weeks=30`, expect.anything());
    });

    it('loads more than the weeks in view: 30, doubled, in calls of at most 156 weeks', async () => {
        const fetchMock = vi.fn((url) => json(url === FIRST ? weeks('2026-09-14') : weeks()));
        vi.stubGlobal('fetch', fetchMock);
        render(<StravaChart apiUrl={API} currentWeek="2026-11-23" />);
        await waitFor(() => expect(chartWeeks()).toEqual(['2026-09-14']));

        // 200 weeks in view: 240, as 156 + 84.
        act(() => PlanChart.mock.lastCall[0].onNearEnd(200));

        await waitFor(() => expect(fetchMock).toHaveBeenCalledTimes(3));
        expect(fetchMock).toHaveBeenCalledWith(`${API}?from=2026-09-21&weeks=156`, expect.anything());
        expect(fetchMock).toHaveBeenCalledWith(`${API}?from=2029-09-17&weeks=84`, expect.anything());
    });

    it('loads no more weeks while reloading (the reload would replace them)', async () => {
        let answerReload;
        const fetchMock = vi.fn(() => json(weeks('2026-09-28')))
            .mockReturnValueOnce(json(weeks('2026-09-14')))
            .mockReturnValueOnce(new Promise((resolve) => {
                answerReload = resolve;
            }));
        vi.stubGlobal('fetch', fetchMock);
        render(<StravaChart apiUrl={API} currentWeek="2026-11-23" />);
        await waitFor(() => expect(chartWeeks()).toEqual(['2026-09-14']));

        await refreshed();
        act(() => PlanChart.mock.lastCall[0].onNearStart());
        act(() => PlanChart.mock.lastCall[0].onNearEnd());
        expect(fetchMock).toHaveBeenCalledTimes(2);

        await act(async () => answerReload(await json(weeks('2026-09-14', '2026-09-21'))));
        await waitFor(() => expect(chartWeeks()).toEqual(['2026-09-14', '2026-09-21']));
        act(() => PlanChart.mock.lastCall[0].onNearEnd());
        expect(fetchMock).toHaveBeenCalledTimes(3);
    });

    it('reloads the weeks loaded so far', async () => {
        const fetchMock = vi.fn((url) => (url === FIRST
            ? json(weeks('2026-08-17', '2026-11-23'))
            : json(weeks('2026-08-24'))));
        vi.stubGlobal('fetch', fetchMock);
        render(<StravaChart apiUrl={API} currentWeek="2026-11-23" />);
        await waitFor(() => expect(chartWeeks()).toEqual(['2026-11-23']));
        act(() => PlanChart.mock.lastCall[0].onNearEnd());
        await waitFor(() => expect(fetchMock).toHaveBeenCalledTimes(2));

        await refreshed();

        // From the first week loaded, as many weeks as are loaded (2 + 1).
        await waitFor(() => expect(fetchMock).toHaveBeenLastCalledWith(`${API}?from=2026-08-17&weeks=3`, expect.anything()));
    });

    it('reloads after Refresh / Reset', async () => {
        const fetchMock = vi.fn()
            .mockReturnValueOnce(json(weeks('2026-11-16')))
            .mockReturnValueOnce(json(weeks('2026-11-16', '2026-11-23')));
        vi.stubGlobal('fetch', fetchMock);
        render(<StravaChart apiUrl={API} currentWeek="2026-11-23" />);
        await waitFor(() => expect(chartWeeks()).toEqual(['2026-11-16']));

        await refreshed();

        await waitFor(() => expect(chartWeeks()).toEqual(['2026-11-16', '2026-11-23']));
        expect(fetchMock).toHaveBeenCalledTimes(2);
    });

    it('keeps the weeks when a reload fails', async () => {
        const fetchMock = vi.fn()
            .mockReturnValueOnce(json(weeks('2026-11-16')))
            .mockReturnValueOnce(json({ error: 'offline' }, 500));
        vi.stubGlobal('fetch', fetchMock);
        render(<StravaChart apiUrl={API} currentWeek="2026-11-23" />);
        await waitFor(() => expect(chartWeeks()).toEqual(['2026-11-16']));

        await refreshed();
        await waitFor(() => expect(fetchMock).toHaveBeenCalledTimes(2));
        await act(() => Promise.resolve());

        expect(chartWeeks()).toEqual(['2026-11-16']);
    });

    it('shows no weeks when they cannot be loaded', async () => {
        vi.stubGlobal('fetch', vi.fn(() => Promise.reject(new Error('offline'))));
        render(<StravaChart apiUrl={API} currentWeek="2026-11-23" />);
        await act(() => Promise.resolve());

        expect(chartWeeks()).toEqual([]);
    });

    it('ignores the answer for an earlier current week', async () => {
        let answerFirst;
        const fetchMock = vi.fn()
            .mockReturnValueOnce(new Promise((resolve) => {
                answerFirst = resolve;
            }))
            .mockReturnValueOnce(json(weeks('2026-11-30')));
        vi.stubGlobal('fetch', fetchMock);
        const { rerender } = render(<StravaChart apiUrl={API} currentWeek="2026-11-23" />);

        rerender(<StravaChart apiUrl={API} currentWeek="2026-11-30" />);
        await waitFor(() => expect(chartWeeks()).toEqual(['2026-11-30']));
        await act(async () => answerFirst(await json(weeks('2026-11-23'))));

        expect(chartWeeks()).toEqual(['2026-11-30']);
    });

    it('stops listening once unmounted', async () => {
        const fetchMock = vi.fn(() => json(weeks('2026-11-16')));
        vi.stubGlobal('fetch', fetchMock);
        const { unmount } = render(<StravaChart apiUrl={API} currentWeek="2026-11-23" />);
        await waitFor(() => expect(chartWeeks()).toEqual(['2026-11-16']));

        unmount();
        await refreshed();

        expect(fetchMock).toHaveBeenCalledTimes(1);
    });
});
