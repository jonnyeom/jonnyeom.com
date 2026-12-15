import { describe, expect, it } from 'vitest';
import {
    addWeeks,
    axisLabel,
    axisLevel,
    axisTicks,
    cellsBetween,
    chartLoadSize,
    chartView,
    chartWeeks,
    weeksBetween,
    weekAverages,
    hasPlan,
    normalizeWeek,
    relativeMiles,
    round1,
    sameSports,
    weekLabel,
    weekLabelWithYear,
    weekTotal,
    withDay,
    zoomedView,
} from './plan.js';

describe('relativeMiles', () => {
    it('weights each sport like the stats (bike ÷3.5, swim ×4, tennis ×2)', () => {
        expect(relativeMiles({ Run: 5 })).toBe(5);
        expect(relativeMiles({ Bike: 35 })).toBe(10);
        expect(relativeMiles({ Swim: 1 })).toBe(4);
        expect(relativeMiles({ Tennis: 1.5 })).toBe(3);
        expect(relativeMiles({ Run: 5, Bike: 35, Swim: 1, Tennis: 1.5 })).toBe(22);
    });

    it('treats a missing day, missing sports and junk as 0', () => {
        expect(relativeMiles(undefined)).toBe(0);
        expect(relativeMiles({})).toBe(0);
        expect(relativeMiles({ Run: 'abc', Hike: 10 })).toBe(0);
    });
});

describe('weekTotal', () => {
    it('adds the relative miles of every day', () => {
        expect(weekTotal({ Mon: { Run: 5 }, Wed: { Bike: 35 }, Sun: { Swim: 1 } })).toBe(19);
        expect(weekTotal({})).toBe(0);
    });
});

describe('hasPlan', () => {
    it('is true when any day has miles', () => {
        expect(hasPlan({ days: { Tue: { Run: 3 } } })).toBe(true);
        expect(hasPlan({ days: {} })).toBe(false);
        expect(hasPlan({ days: { Tue: { Run: 0 } } })).toBe(false);
    });
});

describe('weeks', () => {
    it('labels a week like the stats table', () => {
        expect(weekLabel('2026-11-23')).toBe('11.23');
        expect(weekLabel('2027-01-04')).toBe('1.04');
        expect(weekLabelWithYear('2026-09-14')).toBe('9.14.2026');
        expect(weekLabelWithYear('2027-01-04')).toBe('1.04.2027');
    });

    it('adds weeks across months and years', () => {
        expect(addWeeks('2026-11-23', 1)).toBe('2026-11-30');
        expect(addWeeks('2026-12-28', 1)).toBe('2027-01-04');
        expect(addWeeks('2026-11-23', -8)).toBe('2026-09-28');
    });

    it('normalizes the empty days of the API ([]) to an object', () => {
        expect(normalizeWeek({ weekStart: '2026-11-23', days: [] }).days).toEqual({});
        const days = { Mon: { Run: 5 } };
        const week = normalizeWeek({ weekStart: '2026-11-23', days });
        expect(week.days).toEqual(days);
        expect(week.days).not.toBe(days);
    });

    it('rounds to one decimal', () => {
        expect(round1(21.666)).toBe(21.7);
        expect(round1(5)).toBe(5);
    });
});

describe('sameSports', () => {
    it('ignores the order of the sports and sports without miles', () => {
        expect(sameSports({ Run: 5, Bike: 10 }, { Bike: 10, Run: 5, Swim: 0 })).toBe(true);
        expect(sameSports(undefined, {})).toBe(true);
        expect(sameSports({ Run: 5 }, { Run: 6 })).toBe(false);
    });
});

describe('withDay', () => {
    it('replaces a day, or removes it when nothing is planned', () => {
        const days = { Mon: { Run: 5 }, Tue: { Run: 3 } };
        expect(withDay(days, 'Tue', { Bike: 10 })).toEqual({ Mon: { Run: 5 }, Tue: { Bike: 10 } });
        expect(withDay(days, 'Tue', {})).toEqual({ Mon: { Run: 5 } });
        expect(days).toEqual({ Mon: { Run: 5 }, Tue: { Run: 3 } });
    });
});

describe('cellsBetween', () => {
    const rows = ['2026-11-30', '2026-11-23', '2026-11-16'].map((weekStart) => ({ weekStart }));

    it('lists the rectangle between two cells, whichever comes first', () => {
        const cells = [
            { weekStart: '2026-11-23', day: 'Mon' },
            { weekStart: '2026-11-23', day: 'Tue' },
            { weekStart: '2026-11-16', day: 'Mon' },
            { weekStart: '2026-11-16', day: 'Tue' },
        ];
        expect(cellsBetween(rows, cells[0], cells[3])).toEqual(cells);
        expect(cellsBetween(rows, cells[2], cells[1])).toEqual(cells);
    });

    it('is empty when a week is not shown', () => {
        expect(cellsBetween(rows, { weekStart: '2020-01-06', day: 'Mon' }, { weekStart: '2026-11-16', day: 'Mon' })).toEqual([]);
    });
});

const run = (miles) => ({ Mon: { Run: miles } });

// 49 weeks from 2026-06-22, as the API returns them; `plans` and `actuals` (miles) by week.
const loaded = (plans = {}, actuals = {}) => Array.from({ length: 49 }, (_, i) => addWeeks('2026-06-22', i))
    .map((weekStart) => ({
        weekStart,
        days: plans[weekStart] ?? {},
        actual: weekStart in actuals ? { totalMiles: actuals[weekStart], fiveWeekAverage: 0 } : null,
    }));

const byStart = (weeks) => Object.fromEntries(weeks.map((week) => [week.weekStart, week]));

describe('chartWeeks', () => {
    const CURRENT = '2026-11-23';

    it('shows every week from shownFrom, oldest first, also those without data', () => {
        const weeks = chartWeeks(loaded(), [], CURRENT, '2026-06-29').map((week) => week.weekStart);

        // The 49 weeks loaded, but the first.
        expect(weeks).toHaveLength(48);
        expect(weeks[0]).toBe('2026-06-29');
        expect(weeks.at(-1)).toBe('2027-05-24');
    });

    it('counts the weeks before shownFrom in the averages', () => {
        const weeks = byStart(chartWeeks(loaded({ '2026-07-20': run(5) }, { '2026-06-22': 10 }), [], CURRENT, '2026-07-20'));

        expect(weeks['2026-06-22']).toBeUndefined();
        expect(weeks['2026-07-20'].plannedAverage).toBe(3); // (10 + 0 + 0 + 0 + 5) / 5
    });

    it('averages the plan of the week and the actual miles of the 4 done before it', () => {
        const weeks = byStart(chartWeeks(loaded({
            '2026-06-22': run(99), // Done: its actual miles count, not its plan.
            '2026-07-20': run(5),
            '2026-11-16': run(6),
        }, {
            '2026-06-22': 10, // Before the chart: only counts for the average.
            '2026-11-02': 4,
            '2026-11-16': 50, // The week itself: its plan counts.
        }), [], CURRENT));

        expect(weeks['2026-07-20'].plannedAverage).toBe(3); // (10 + 0 + 0 + 0 + 5) / 5
        expect(weeks['2026-11-16'].plannedAverage).toBe(2); // (0 + 0 + 4 + 0 + 6) / 5
    });

    it('counts the plans of the current and later weeks', () => {
        const weeks = byStart(chartWeeks(loaded({
            '2026-11-16': run(99),
            [CURRENT]: run(8),
            '2026-11-30': run(10),
        }, { '2026-11-09': 2, '2026-11-16': 6, [CURRENT]: 3 }), [], CURRENT));

        expect(weeks['2026-11-30'].plannedAverage).toBe(5.2); // (0 + 2 + 6 + 8 planned + 10) / 5
    });

    it('has no planned average for a week without plan', () => {
        const weeks = byStart(chartWeeks(loaded({ '2026-11-16': run(6) }), [], CURRENT));

        expect(weeks['2026-11-23'].plannedAverage).toBeNull();
    });

    it('has no planned average without the 5 weeks', () => {
        // E.g. the weeks of the chart could not be loaded, only the table's.
        const table = [
            { weekStart: '2026-11-09', days: run(4) },
            { weekStart: '2026-11-16', days: run(6) },
        ];

        expect(chartWeeks([], table, CURRENT).map((week) => week.plannedAverage)).toEqual([null, null]);
    });

    it('uses the latest weeks over the loaded ones', () => {
        const weeks = byStart(chartWeeks(loaded({ '2026-11-16': run(6) }), [{ weekStart: '2026-11-16', days: run(16) }], CURRENT));

        expect(weeks['2026-11-16'].days).toEqual(run(16));
        expect(weeks['2026-11-16'].plannedAverage).toBe(3.2);
    });

    it('takes in the latest weeks after the loaded ones', () => {
        const weeks = chartWeeks(loaded(), [{ weekStart: '2027-05-31', days: run(3) }], CURRENT, '2026-06-22');

        expect(weeks.at(-1).weekStart).toBe('2027-05-31');
    });
});

describe('the chart\'s axis', () => {
    const weeks = Array.from({ length: 60 }, (_, i) => ({ weekStart: addWeeks('2026-11-02', i) }));

    it('labels weeks while a week has 20px, else months, as many as have 40px', () => {
        expect(axisLevel(25, 1100)).toEqual({ level: 'week', step: 1 });
        expect(axisLevel(12, 340)).toEqual({ level: 'week', step: 1 });
        expect(axisLevel(60, 1100)).toEqual({ level: 'month', step: 1 });
        expect(axisLevel(260, 1100)).toEqual({ level: 'month', step: 3 });
        expect(axisLevel(260, 340)).toEqual({ level: 'month', step: 12 });
    });

    it('labels every week, or the first week of every step-th month from January', () => {
        expect(axisTicks(weeks, 0, 4, { level: 'week' })).toEqual([0, 1, 2, 3, 4]);
        // 2026-11-02, 2026-12-07, 2027-01-04, 2027-02-01.
        expect(axisTicks(weeks, 0, 13, { level: 'month', step: 1 })).toEqual([0, 5, 9, 13]);
        // January and July 2027.
        expect(axisTicks(weeks, 0, 59, { level: 'month', step: 6 })).toEqual([9, 35]);
    });

    it('labels the first week shown when no month starts in view', () => {
        expect(axisTicks(weeks, 1, 3, { level: 'month', step: 1 })).toEqual([1]);
    });

    it('labels a week as 9.14, a month as Sep, January as its year', () => {
        expect(axisLabel('2026-09-14', 'week')).toBe('9.14');
        expect(axisLabel('2026-09-14', 'month')).toBe('Sep');
        expect(axisLabel('2027-01-04', 'month')).toBe('2027');
    });
});

describe('chartLoadSize', () => {
    it('loads 30 weeks, doubled until more than are in view', () => {
        expect(chartLoadSize(12)).toBe(30);
        expect(chartLoadSize(25)).toBe(30);
        expect(chartLoadSize(30)).toBe(60);
        expect(chartLoadSize(59)).toBe(60);
        expect(chartLoadSize(100)).toBe(120);
        expect(chartLoadSize(200)).toBe(240);
    });
});

describe('chartView', () => {
    const weeks = Array.from({ length: 100 }, (_, i) => ({ weekStart: addWeeks('2026-01-05', i) }));

    it('shows the current week a third in, with no more weeks after it than are loaded at first', () => {
        // 2026-11-23 is week 46: 9 weeks before it, 15 after (CHART_WEEKS_AHEAD).
        expect(chartView(weeks, '2026-11-23', 25)).toEqual({ min: 37, max: 61 });
        // Phones: 4 before, 7 after.
        expect(chartView(weeks, '2026-11-23', 12)).toEqual({ min: 42, max: 53 });
    });

    it('counts the weeks from one Monday to another', () => {
        expect(weeksBetween('2026-11-23', '2027-01-04')).toBe(6);
        expect(weeksBetween('2026-11-23', '2026-11-09')).toBe(-2);
    });

    it('stays within the weeks there are', () => {
        expect(chartView(weeks, '2026-01-12', 25)).toEqual({ min: 0, max: 24 });
        expect(chartView(weeks.slice(0, 50), '2026-11-23', 25)).toEqual({ min: 25, max: 49 });
        expect(chartView(weeks.slice(0, 10), '2026-01-12', 25)).toEqual({ min: 0, max: 9 });
    });
});

describe('weekAverages', () => {
    it('has the actual average of the stats, null without stats', () => {
        const averages = weekAverages([
            { weekStart: '2026-11-16', days: {}, actual: { totalMiles: 6, fiveWeekAverage: 4.2 } },
            { weekStart: '2026-11-23', days: {}, actual: null },
        ], '2026-11-23');

        expect(averages.get('2026-11-16').actualAverage).toBe(4.2);
        expect(averages.get('2026-11-23').actualAverage).toBeNull();
    });
});

describe('zoomedView', () => {
    const limits = { total: 100, minCount: 4, maxCount: 260 };

    it('keeps the week under the fingers where it is', () => {
        // 20 weeks from index 10 (left edge 9.5), fingers in the middle (week 19.5), spread to twice as far.
        expect(zoomedView({ focus: 19.5, at: 0.5, count: 10, ...limits })).toEqual({ start: 14.5, count: 10, min: 15, max: 24 });
    });

    it('zooms in small steps, not a week on each side at once', () => {
        // 2% further apart: 20 weeks become 19.6, still shown as 20 until the fingers move on.
        const view = zoomedView({ focus: 19.5, at: 0.5, count: 20 / 1.02, ...limits });
        expect(view.count).toBeCloseTo(19.61, 2);
        expect(view.max - view.min + 1).toBe(20);
    });

    it('stays within the weeks there are and the zoom limits', () => {
        expect(zoomedView({ focus: 1, at: 0.5, count: 2, ...limits })).toEqual({ start: -0.5, count: 4, min: 0, max: 3 });
        expect(zoomedView({ focus: 99, at: 0.5, count: 500, ...limits })).toEqual({ start: -0.5, count: 100, min: 0, max: 99 });
    });
});
