/**
 * Weekly plan helpers shared by the planner components. Distances are miles.
 */

export const DAYS = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];

// Same weighting as the stats (App\Enum\SportType::relativeDistance()).
export const SPORTS = [
    { type: 'Run', icon: 'person-running', factor: 1 },
    { type: 'Bike', icon: 'person-biking', factor: 1 / 3.5 },
    { type: 'Swim', icon: 'person-swimming', factor: 4 },
    { type: 'Tennis', icon: 'table-tennis-paddle-ball', factor: 2 },
];

export const MAX_MILES = 300;

// As App\Entity\StravaWeeklyPlan::MAX_NOTES_LENGTH and App\Entity\StravaDayPlan::MAX_NOTES_LENGTH.
export const MAX_WEEK_NOTES_LENGTH = 2000;
export const MAX_DAY_NOTES_LENGTH = 500;

export const round1 = (value) => Math.round(value * 10) / 10;

export const addWeeks = (weekStart, weeks) => {
    const date = new Date(`${weekStart}T00:00:00Z`);
    date.setUTCDate(date.getUTCDate() + weeks * 7);
    return date.toISOString().slice(0, 10);
};

// "2026-11-23" -> "11.23", like the stats table.
export const weekLabel = (weekStart) => {
    const [, month, day] = weekStart.split('-');
    return `${Number(month)}.${day}`;
};

// With the year: "2026-09-14" -> "9.14.2026" (e.g. the chart's tooltip).
export const weekLabelWithYear = (weekStart) => `${weekLabel(weekStart)}.${weekStart.slice(0, 4)}`;

const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

/**
 * What the chart's axis labels, by the room a week has on it (`pixels` for `visible` weeks): `level`, each
 * week while a week has 20px, else months: every `step` months (1, 2, 3, 4, 6 or 12, counted from
 * January), as few as give a label 40px.
 */
export const axisLevel = (visible, pixels) => {
    const perWeek = pixels / Math.max(visible, 1);
    if (perWeek >= 20) {
        return { level: 'week', step: 1 };
    }
    const perMonth = perWeek * (52 / 12);
    return { level: 'month', step: [1, 2, 3, 4, 6].find((months) => perMonth * months >= 40) ?? 12 };
};

/**
 * The weeks the axis labels (indexes into `weeks`, from `min` to `max`): every week, or the first week of
 * every `step`-th month (the week whose Monday is one of its first 7 days); the first week shown when none
 * of those is.
 */
export const axisTicks = (weeks, min, max, { level, step = 1 }) => {
    const indexes = [];
    for (let index = Math.max(0, Math.ceil(min)); index <= Math.min(weeks.length - 1, Math.floor(max)); index++) {
        indexes.push(index);
    }
    if (level === 'week') {
        return indexes;
    }
    const starts = indexes.filter((index) => {
        const [, month, day] = weeks[index].weekStart.split('-').map(Number);
        return day <= 7 && (month - 1) % step === 0;
    });
    return starts.length > 0 ? starts : indexes.slice(0, 1);
};

/** The axis label of a week: "9.14", or its month: "Sep", January as its year ("2027"). */
export const axisLabel = (weekStart, level) => {
    const [year, month] = weekStart.split('-');
    if (level === 'week') {
        return weekLabel(weekStart);
    }
    return month === '01' ? year : MONTHS[Number(month) - 1];
};

export const relativeMiles = (sports) =>
    SPORTS.reduce((total, sport) => total + (Number(sports?.[sport.type]) || 0) * sport.factor, 0);

export const weekTotal = (days) => DAYS.reduce((total, day) => total + relativeMiles(days?.[day]), 0);

// Planned miles or day notes.
export const hasPlan = (week) => DAYS.some((day) => relativeMiles(week.days?.[day]) > 0)
    || Object.keys(week.dayNotes ?? {}).length > 0;

// Whether two days plan the same miles (the order of the sports doesn't matter).
export const sameSports = (a, b) => SPORTS.every(({ type }) => (Number(a?.[type]) || 0) === (Number(b?.[type]) || 0));

export const isSameCell = (a, b) => a.weekStart === b.weekStart && a.day === b.day;

/** The week's days with one day replaced; a day without sports is removed. */
export const withDay = (days, day, sports) => {
    const { [day]: _replaced, ...others } = days;
    return Object.keys(sports ?? {}).length === 0 ? others : { ...others, [day]: sports };
};

// The items from a to b (in either order), both included.
const between = (list, a, b) => {
    const [start, end] = [list.indexOf(a), list.indexOf(b)].toSorted((x, y) => x - y);
    return start < 0 ? [] : list.slice(start, end + 1);
};

/** The cells of the rectangle between two cells ({ weekStart, day }), in the order of the rows. */
export const cellsBetween = (rows, from, to) => {
    const days = between(DAYS, from.day, to.day);
    return between(rows.map((week) => week.weekStart), from.weekStart, to.weekStart)
        .flatMap((weekStart) => days.map((day) => ({ weekStart, day })));
};

export const cellLabel = ({ weekStart, day }) => `${day} ${weekLabel(weekStart)}`;

/** The week's day notes with one day's replaced; an empty note is removed. */
export const withDayNote = (dayNotes, day, note) => {
    const { [day]: _replaced, ...others } = dayNotes;
    return note?.trim() ? { ...others, [day]: note } : others;
};

// The API returns [] for a week without plan (or day notes); the grid always works with objects.
const asObject = (value) => (Array.isArray(value) || !value ? {} : { ...value });

export const normalizeWeek = (week) => ({ ...week, days: asObject(week.days), dayNotes: asObject(week.dayNotes) });

// Inputs of at least 16px, so phones don't zoom in when one is focused.
export const inputSize = (compact) => (compact ? '' : ' is-small');

// The chart (Plan and Progress pages) loads 10 weeks before the current one and 15 after it (30 with the 4
// before them, for the averages), then more before or after whenever it is panned or zoomed to its first or
// last weeks (useChartWeeks(), chartLoadSize()). It shows 25 of them (12 on phones) around the current week
// (see chartView()), until zoomed or panned.
export const CHART_WEEKS_BEFORE = 10;
export const CHART_WEEKS_AHEAD = 15;
export const CHART_LOAD_WEEKS = 30;
export const CHART_VIEW_WEEKS = 25;
export const CHART_VIEW_WEEKS_COMPACT = 12;

/** The number of weeks from one Monday to another (negative when it is before). */
export const weeksBetween = (from, to) => Math.round((Date.parse(`${to}T00:00:00Z`) - Date.parse(`${from}T00:00:00Z`)) / (7 * 86_400_000));

// The 5-week averages: of the week and the 4 before it.
export const AVERAGE_WEEKS = 5;

/**
 * The 5-week averages of each week: `plannedAverage`, of the week's plan and the 4 weeks before it, which
 * count their actual miles once done (before the current week) and their plan otherwise; null for a week
 * without plan, or without all 5 weeks in `weeks`. `actualAverage`: the stats' (null without stats).
 *
 * Returns a Map by weekStart.
 */
export const weekAverages = (weeks, currentWeek) => {
    const byStart = new Map(weeks.map((week) => [week.weekStart, week]));
    const miles = (week, planned) => (planned || week.weekStart >= currentWeek
        ? weekTotal(week.days)
        : week.actual?.totalMiles ?? 0);

    return new Map(weeks.map((week) => {
        const counted = Array.from({ length: AVERAGE_WEEKS }, (_, index) => byStart.get(addWeeks(week.weekStart, -index)));
        const planned = weekTotal(week.days) <= 0 || counted.includes(undefined)
            ? null
            : round1(counted.reduce((sum, other, index) => sum + miles(other, index === 0), 0) / AVERAGE_WEEKS);
        return [week.weekStart, { plannedAverage: planned, actualAverage: week.actual?.fiveWeekAverage ?? null }];
    }));
};

/**
 * The weeks of the chart, oldest first, each with its planned 5-week average (`plannedAverage`, see
 * weekAverages()): from `shownFrom` (the weeks before it are only for the averages). `loaded` are the
 * chart's weeks (useChartWeeks()); `latest` overrides them and adds to them (e.g. the weeks being edited).
 */
export const chartWeeks = (loaded, latest, currentWeek, shownFrom = null) => {
    const byStart = new Map([...loaded, ...latest].map((week) => [week.weekStart, week]));
    const all = [...byStart.values()].toSorted((a, b) => a.weekStart.localeCompare(b.weekStart));
    const averages = weekAverages(all, currentWeek);

    return all
        .filter((week) => shownFrom === null || week.weekStart >= shownFrom)
        .map((week) => ({ ...week, plannedAverage: averages.get(week.weekStart).plannedAverage }));
};

/**
 * How many weeks the chart loads at once after its first ones, with `visible` weeks in view: 30, doubled
 * (60, 120, 240…) until more than are in view.
 */
export const chartLoadSize = (visible) => {
    let size = CHART_LOAD_WEEKS;
    while (size <= visible) {
        size *= 2;
    }
    return size;
};

/**
 * The weeks the chart shows until zoomed or panned (indexes into `weeks`): `count` of them, the current week
 * a third in, but no more than CHART_WEEKS_AHEAD weeks after it (those loaded first: the view doesn't move
 * when more are loaded); within the weeks there are.
 */
export const chartView = (weeks, currentWeek, count) => {
    const current = weeks.findIndex((week) => week.weekStart === currentWeek);
    const before = Math.max(Math.floor(count / 3), count - 1 - CHART_WEEKS_AHEAD);
    const start = Math.max(0, Math.min((current < 0 ? weeks.length : current) - before, weeks.length - count));
    return { min: start, max: Math.min(weeks.length, start + count) - 1 };
};

/**
 * The chart's view after zooming to `count` weeks (fractional), with the point `focus` staying under `at`
 * (0 = left edge, 1 = right edge of the chart): a pinch follows the fingers 1:1. Points are in weeks: week i
 * spans i - 0.5 to i + 0.5. Between `minCount` and `maxCount` weeks, within the `total`
 * weeks there are. Returns `start` (the left edge, in weeks: index - 0.5) and `count`, both fractional, and
 * the `min` and `max` indexes to show.
 */
export const zoomedView = ({ focus, at, count, total, minCount, maxCount }) => {
    const n = Math.max(Math.min(count, maxCount, total), Math.min(minCount, total));
    const start = Math.min(Math.max(focus - at * n, -0.5), total - 0.5 - n);
    const min = Math.max(Math.round(start + 0.5), 0);
    return { start, count: n, min, max: Math.min(min + Math.round(n) - 1, total - 1) };
};
