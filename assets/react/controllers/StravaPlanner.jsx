import {
    CellStyleModule,
    ClientSideRowModelModule,
    colorSchemeDark,
    CustomEditorModule,
    ModuleRegistry,
    RowStyleModule,
    themeQuartz,
    TooltipModule,
    ValidationModule,
} from 'ag-grid-community';
import { AgGridReact, useGridCellEditor } from 'ag-grid-react';
import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import PlanChart from '../components/PlanChart.jsx';
import useChartWeeks from '../components/useChartWeeks.js';
import useMediaQuery from '../components/useMediaQuery.js';
import WeekActionBar from '../components/WeekActionBar.jsx';
import {
    addWeeks,
    cellLabel,
    cellsBetween,
    chartWeeks,
    DAYS,
    hasPlan,
    inputSize,
    isSameCell,
    MAX_DAY_NOTES_LENGTH,
    MAX_MILES,
    MAX_NAME_LENGTH,
    MAX_WEEK_NOTES_LENGTH,
    normalizeWeek,
    relativeMiles,
    round1,
    sameSports,
    SPORTS,
    weekLabel,
    weekTotal,
    withDay,
    withDayNote,
} from '../plan.js';

// Only the features this grid uses.
ModuleRegistry.registerModules([
    ClientSideRowModelModule,
    CustomEditorModule,
    RowStyleModule,
    CellStyleModule,
    TooltipModule,
    ...(import.meta.env?.DEV ? [ValidationModule] : []),
]);

const LOAD_MORE_WEEKS = 8;

const DEFAULT_COL_DEF = { sortable: false, resizable: false, suppressMovable: true };
const getRowId = ({ data }) => data.weekStart;

/** Calls the plan API; throws with the API's error message. */
const api = async (url, options = {}) => {
    const response = await fetch(url, {
        credentials: 'same-origin',
        ...options,
        headers: { Accept: 'application/json', ...options.headers },
    });
    const body = await response.json().catch(() => ({}));
    if (!response.ok) {
        throw new Error(body.error ?? `Request failed (${response.status})`);
    }
    return body;
};

/**
 * State with a ref that always holds its latest value: the grid's handlers may run before the next render
 * (e.g. tapping Paste also saves an open day popup), or with the handlers of the previous one.
 */
const useLatestState = (initial) => {
    const ref = useRef(initial);
    const [value, setValue] = useState(initial);
    const set = useCallback((update) => {
        ref.current = typeof update === 'function' ? update(ref.current) : update;
        setValue(ref.current);
    }, []);

    return [value, set, ref];
};

// A day cell's value: its sports (miles by sport type) and its note.
const dayValue = (data, day) => ({
    sports: data.days[day] ?? {},
    note: data.dayNotes?.[day] ?? '',
    name: data.dayNames?.[day] ?? '',
});

const hasValue = ({ sports, note, name }) => relativeMiles(sports) > 0 || Boolean(note) || Boolean(name);

// The week with a day's value ({ sports, note, name }).
const withDayValue = (week, day, { sports, note, name }) => ({
    days: withDay(week.days, day, sports),
    dayNotes: withDayNote(week.dayNotes, day, note),
    dayNames: withDayNote(week.dayNames, day, name),
});

/**
 * Day cell: relative miles and the icons of the planned sports (on phones: "*" for several sports), and a
 * note icon for a day with notes or a name (on phones: a dot); its tooltip has them.
 */
const DayCellRenderer = ({ value, compact }) => {
    const { sports, name } = value;
    const note = value.note || name;
    const miles = relativeMiles(sports);
    if (miles <= 0 && !note) {
        return null;
    }
    const planned = SPORTS.filter((sport) => sports[sport.type] > 0);
    const noteIcon = note && (compact
        ? <span className="has-text-grey" aria-label="Has notes"> •</span>
        : <span className="icon is-small ml-1 has-text-grey" aria-label="Has notes"><i className="fas fa-note-sticky" /></span>);

    return (
        <>
            {compact ? <span>{miles > 0 && round1(miles)}{planned.length > 1 && '*'}{noteIcon}</span> : (
                <span className="icon-text is-flex-wrap-nowrap">
                    {miles > 0 && <span>{round1(miles)}</span>}
                    {planned.map((sport) => (
                        <span key={sport.type} className="icon is-small ml-1">
                            <i className={`fas fa-${sport.icon}`} />
                        </span>
                    ))}
                    {noteIcon}
                </span>
            )}
            {miles > 0 && <span className="strava-plan-fill" />}
        </>
    );
};

const isDay = (colDef) => DAYS.includes(colDef.colId);

// Ctrl/⌘/Shift+click selects days instead of opening their popup.
const isSelectClick = (event) => event.type === 'click' && (event.ctrlKey || event.metaKey || event.shiftKey);

const isFillHandle = (event) => Boolean(event.target.closest?.('.strava-plan-fill'));

// The week of the row under the pointer, if any.
const weekAt = ({ clientX, clientY }) =>
    document.elementFromPoint(clientX, clientY)?.closest('.strava-plan-grid .ag-row')?.getAttribute('row-id');

const cellSelector = ({ weekStart, day }) => `.strava-plan-grid .ag-row[row-id="${weekStart}"] [col-id="${day}"]`;

const dayTooltip = ({ value: { sports, note, name } }) => {
    const lines = SPORTS.filter((sport) => sports[sport.type] > 0).map((sport) => `${sport.type}: ${sports[sport.type]} mi`);
    return [...(name ? [name] : []), ...lines, ...(note ? [note] : [])].join('\n') || undefined;
};

/**
 * Week cell: the week; on phones a dot for its name or notes (their column is hidden). Its tooltip has the
 * name.
 */
const WeekCellRenderer = ({ data, compact }) => (
    <span>{weekLabel(data.weekStart)}{compact && (data.notes || data.name) && <span className="has-text-grey"> •</span>}</span>
);

/** Notes cell: the week's name, or its notes when it has none. Tapping it shows both. */
const NotesCellRenderer = ({ data }) => (data.name
    ? <span className="has-text-weight-semibold">{data.name}</span>
    : <span>{data.notes}</span>);

// The sports with miles of the popup's inputs.
const draftSports = (draft) => Object.fromEntries(SPORTS
    .map((sport) => [sport.type, Number(draft[sport.type]) || 0])
    .filter(([, miles]) => miles > 0));

/**
 * Popup editor of one day: its name, miles per sport and notes. Enter saves (but adds a line in the notes),
 * Escape cancels.
 */
const DayEditor = ({ value, onValueChange, stopEditing, colDef, data, compact }) => {
    const [draft, setDraft] = useState(() =>
        Object.fromEntries(SPORTS.map((sport) => [sport.type, value.sports[sport.type]?.toString() ?? ''])));
    const [note, setNote] = useState(value.note);
    const [name, setName] = useState(value.name);
    const firstInput = useRef(null);

    useGridCellEditor({ isPopup: () => true });

    useEffect(() => {
        firstInput.current?.focus();
        firstInput.current?.select();
    }, []);

    const update = (type, input) => {
        const next = { ...draft, [type]: input };
        setDraft(next);
        onValueChange({ sports: draftSports(next), note, name });
    };

    const updateNote = (input) => {
        setNote(input);
        onValueChange({ sports: draftSports(draft), note: input, name });
    };

    const updateName = (input) => {
        setName(input);
        onValueChange({ sports: draftSports(draft), note, name: input });
    };

    const clear = () => {
        setDraft(Object.fromEntries(SPORTS.map((sport) => [sport.type, ''])));
        setNote('');
        setName('');
        onValueChange({ sports: {}, note: '', name: '' });
    };

    return (
        <div className="box p-3 mb-0" style={{ width: '16rem', maxWidth: 'calc(100vw - 2rem)' }}>
            <p className="has-text-weight-semibold mb-2">
                {colDef.headerName} {weekLabel(data.weekStart)}
            </p>
            <label className="is-sr-only" htmlFor="plan-day-name">Day name</label>
            <input
                id="plan-day-name"
                className={`input${inputSize(compact)} mb-2`}
                type="text"
                maxLength={MAX_NAME_LENGTH}
                placeholder="Name, e.g. FTP Ride 1hr & Legs"
                value={name}
                onChange={(e) => updateName(e.target.value)}
            />
            {SPORTS.map((sport, index) => (
                <div key={sport.type} className="is-flex is-align-items-center mb-2">
                    <label className="is-flex is-align-items-center is-flex-shrink-0" style={{ width: '6rem' }} htmlFor={`plan-${sport.type}`}>
                        <span className="icon"><i className={`fas fa-${sport.icon}`} /></span>
                        <span className="is-size-7">{sport.type}</span>
                    </label>
                    <input
                        id={`plan-${sport.type}`}
                        ref={index === 0 ? firstInput : undefined}
                        className={`input${inputSize(compact)}`}
                        type="number"
                        inputMode="decimal"
                        min="0"
                        max={MAX_MILES}
                        step="0.1"
                        placeholder="mi"
                        value={draft[sport.type]}
                        onChange={(e) => update(sport.type, e.target.value)}
                    />
                </div>
            ))}
            <label className="is-sr-only" htmlFor="plan-day-notes">Day notes</label>
            <textarea
                id="plan-day-notes"
                className={`textarea${inputSize(compact)}`}
                rows={2}
                maxLength={MAX_DAY_NOTES_LENGTH}
                placeholder="Notes, e.g. the workout"
                value={note}
                onChange={(e) => updateNote(e.target.value)}
            />
            <div className="is-flex is-justify-content-space-between is-align-items-center mt-3">
                <span className="is-size-7 has-text-grey">{round1(relativeMiles(draft))} rel. mi</span>
                <div className="buttons mb-0">
                    <button type="button" className="button is-small mb-0" onClick={clear}>Clear</button>
                    <button type="button" className="button is-small is-link mb-0" onClick={() => stopEditing()}>Done</button>
                </div>
            </div>
        </div>
    );
};

// Tapping the notes (or Enter on them) edits the week's name and notes in a popup. On phones (no Notes
// column) the week bar's Notes opens it.
const opensNotes = (colDef) => colDef.field === 'notes';

/** The popup's editor of the week's name and notes: Save saves them if changed, Cancel closes it. */
const WeekNotesEditor = ({ week, compact, onSave, onClose }) => {
    const [name, setName] = useState(week.name ?? '');
    const [notes, setNotes] = useState(week.notes ?? '');

    return (
        <>
            <label className="is-sr-only" htmlFor="strava-plan-notes-name">Week name</label>
            <input
                id="strava-plan-notes-name"
                className={`input${inputSize(compact)} mb-2`}
                type="text"
                maxLength={MAX_NAME_LENGTH}
                placeholder="Name (e.g. FTP build phase 1 week 4)"
                value={name}
                onChange={(e) => setName(e.target.value)}
            />
            <label className="is-sr-only" htmlFor="strava-plan-notes-text">Week notes</label>
            <textarea
                id="strava-plan-notes-text"
                className={`textarea${inputSize(compact)} mb-2`}
                rows={4}
                maxLength={MAX_WEEK_NOTES_LENGTH}
                placeholder="Notes (e.g. long run Saturday, recovery week)"
                value={notes}
                onChange={(e) => setNotes(e.target.value)}
            />
            <div className="buttons is-right mb-0">
                <button type="button" className="button is-small mb-0" onClick={onClose}>Cancel</button>
                <button
                    type="button"
                    className="button is-small is-link mb-0"
                    onClick={() => {
                        if (name !== (week.name ?? '') || notes !== (week.notes ?? '')) {
                            onSave(name, notes);
                        }
                        onClose();
                    }}
                >
                    Save
                </button>
            </div>
        </>
    );
};

export default function StravaPlanner({ apiUrl, currentWeek: initialCurrentWeek = null }) {
    const importInput = useRef(null);
    const gridRef = useRef(null);
    const saveQueue = useRef({});
    const [weeks, setWeeks, weeksRef] = useLatestState([]);
    // Given by the page, so the chart loads at once; the API's is the same.
    const [currentWeek, setCurrentWeek] = useState(initialCurrentWeek);
    // Changed to reload the weeks of the chart.
    const [chartVersion, setChartVersion] = useState(0);
    // What was copied last: { week } or { cell, value } (a day; value: { sports, note }).
    const [copied, setCopied, copiedRef] = useLatestState(null);
    const [selectedCells, setSelectedCells, selectedCellsRef] = useLatestState([]);
    // Where Shift+click selects from.
    const anchorCell = useRef(null);
    const [selectedWeeks, setSelectedWeeks, selectedWeeksRef] = useLatestState([]);
    // Dragging a day's corner: { from, to }, the cells it is dragged from and to.
    const [fill, setFill] = useState(null);
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState(null);
    const [notice, setNotice] = useState(null);
    const dark = useMediaQuery('(prefers-color-scheme: dark)');
    // Phones: all 7 days fit; totals go under the week, the other columns are hidden.
    const compact = useMediaQuery('(max-width: 768px)');
    // Tablets and phones (Bulma's touch): shorter headers.
    const touch = useMediaQuery('(max-width: 1023px)');
    // The week whose notes are open (tapping its notes shows them in full).
    const [notesWeek, setNotesWeek] = useState(null);
    const notesDialog = useRef(null);

    // Half the default side padding of the cells (16px), for more room in the narrow columns below. Their
    // widths add up to at most 910px, so the grid fits its container (is-max-desktop) from a 1024px
    // window on (928px).
    const theme = useMemo(() => {
        const base = themeQuartz.withParams({ cellHorizontalPaddingScale: 0.5 });
        return dark ? base.withPart(colorSchemeDark) : base;
    }, [dark]);

    useEffect(() => {
        api(apiUrl)
            .then((body) => {
                setWeeks(() => body.weeks.map(normalizeWeek));
                setCurrentWeek(body.currentWeek);
            })
            .catch((e) => setError(e.message))
            .finally(() => setLoading(false));
    }, [apiUrl, setWeeks]);

    // The weeks of the table are the up-to-date ones (edited here). Shown once the chart's are loaded, so
    // the chart opens at the current week with all its weeks.
    const {
        weeks: loadedChartWeeks,
        loadEarlier: loadEarlierChartWeeks,
        loadLater: loadLaterChartWeeks,
    } = useChartWeeks(apiUrl, currentWeek, chartVersion);
    // The planned 5-week averages reloaded after a save changed them (of the week saved and the 4 after it),
    // by weekStart: { value, request }. Over those of the weeks loaded before.
    const [savedAverages, setSavedAverages] = useState(() => new Map());
    const averageRequests = useRef(0);
    const withSavedAverage = useCallback((week) => (savedAverages.has(week.weekStart)
        ? { ...week, plannedAverage: savedAverages.get(week.weekStart).value }
        : week), [savedAverages]);
    const shownChartWeeks = useMemo(
        () => (loadedChartWeeks === null ? [] : chartWeeks(loadedChartWeeks, weeks).map(withSavedAverage)),
        [loadedChartWeeks, weeks, withSavedAverage],
    );

    const replaceWeek = (to) => setWeeks((current) => current.map((week) => (week.weekStart === to.weekStart ? to : week)));

    // A week's plan counts in the 5-week averages of the week and the 4 after it (WeeklyPlanManager::getWeeks()).
    // Saves of several weeks (paste, fill) reload them at once: a week takes the average of the request started
    // last, which saw the most saves, whatever order they are answered in.
    const reloadAverages = (weekStart) => {
        const request = ++averageRequests.current;
        api(`${apiUrl}?from=${weekStart}&weeks=5`)
            .then((body) => setSavedAverages((current) => {
                const next = new Map(current);
                body.weeks
                    .filter((week) => (current.get(week.weekStart)?.request ?? 0) < request)
                    .forEach((week) => next.set(week.weekStart, { value: week.plannedAverage ?? null, request }));
                return next;
            }))
            // The averages loaded before stay.
            .catch(() => {});
    };

    // Shows the change at once, then saves the week; resolves to whether that worked. Saves of the same
    // week are queued, so they reach the server in order. After the last one, the week is shown as the
    // server last confirmed it, so a failed change is undone.
    const updateWeek = async (weekStart, changes) => {
        const current = weeksRef.current.find((week) => week.weekStart === weekStart);
        const next = { ...current, ...changes(current) };
        replaceWeek(next);
        setError(null);

        const confirmed = saveQueue.current[weekStart] ?? Promise.resolve(current);
        const save = confirmed.then(() => api(`${apiUrl}/${weekStart}`, {
            method: 'PUT',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                days: next.days,
                notes: next.notes ?? null,
                dayNotes: next.dayNotes ?? {},
                name: next.name ?? null,
                dayNames: next.dayNames ?? {},
            }),
        })).then(normalizeWeek);
        const settled = save.catch(() => confirmed);
        saveQueue.current[weekStart] = settled;

        const failure = await save.then(() => null, (e) => e);
        if (failure) {
            setError(failure.message);
        } else {
            reloadAverages(weekStart);
        }
        if (saveQueue.current[weekStart] === settled) {
            replaceWeek(await settled);
        }
        return !failure;
    };

    const copyWeek = (week) => {
        setCopied({ week });
        setSelectedCells([]);
        // Start a fresh selection: the weeks tapped next are where it gets pasted.
        setSelectedWeeks([]);
        setNotice(`Copied ${weekLabel(week.weekStart)}. Select the weeks to paste it into.`);
    };

    const copyDay = (cell) => {
        const value = valueOf(cell);
        // Pasting nothing would delete the plans of the days it is pasted into.
        if (!hasValue(value)) {
            setNotice(`Nothing is planned on ${cellLabel(cell)} to copy.`);
            return;
        }
        setCopied({ cell, value });
        // Like copyWeek(): the days selected next are where it gets pasted.
        setSelectedCells([]);
        anchorCell.current = cell;
        setNotice(`Copied ${cellLabel(cell)}. Ctrl/⌘/Shift+click the days to paste it into.`);
    };

    // Pastes the days (activities, day notes and names) of a copied week into each target week (keeping its
    // week name and notes).
    const pasteWeeks = async (source, targets) => {
        const planned = targets.filter(hasPlan).map((week) => weekLabel(week.weekStart));
        if (planned.length > 0 && !window.confirm(`Replace the plan of ${planned.join(', ')} with ${weekLabel(source.weekStart)}?`)) {
            return;
        }
        const saved = await Promise.all(targets.map((week) => updateWeek(week.weekStart, () => ({
            days: source.days,
            dayNotes: source.dayNotes,
            dayNames: source.dayNames,
        }))));
        const pasted = targets.filter((week, index) => saved[index]).map((week) => weekLabel(week.weekStart));
        if (pasted.length > 0) {
            setNotice(`Pasted ${weekLabel(source.weekStart)} into ${pasted.join(', ')}.`);
        }
    };

    const isShown = ({ weekStart }) => weeksRef.current.some((week) => week.weekStart === weekStart);

    // The day value ({ sports, note }) of a cell ({ weekStart, day }).
    const valueOf = ({ weekStart, day }) => {
        const week = weeksRef.current.find((other) => other.weekStart === weekStart);
        return week ? dayValue(week, day) : { sports: {}, note: '', name: '' };
    };

    // Copies the activities, notes and name of a day into each cell ({ weekStart, day }); saves every changed
    // week once.
    const fillCells = async (source, value, cells) => {
        const changed = cells.filter((cell) => {
            const current = valueOf(cell);
            return isShown(cell)
                && (!sameSports(current.sports, value.sports) || current.note !== value.note || current.name !== value.name);
        });
        if (changed.length === 0) {
            return;
        }
        const planned = changed.filter((cell) => hasValue(valueOf(cell))).map(cellLabel);
        if (planned.length > 0 && !window.confirm(`Replace ${planned.join(', ')} with ${cellLabel(source)}?`)) {
            return;
        }
        const weekStarts = [...new Set(changed.map((cell) => cell.weekStart))];
        const saved = await Promise.all(weekStarts.map((weekStart) => updateWeek(weekStart, (week) => {
            const days = changed.filter((cell) => cell.weekStart === weekStart).map((cell) => cell.day);
            return days.reduce((all, day) => ({ ...all, ...withDayValue(all, day, value) }), week);
        })));
        const filled = changed.filter((cell) => saved[weekStarts.indexOf(cell.weekStart)]).map(cellLabel);
        if (filled.length > 0) {
            setNotice(`Copied ${cellLabel(source)} to ${filled.join(', ')}.`);
        }
    };

    const clearWeeks = (targets) => {
        if (window.confirm(`Clear the plan of ${targets.map((week) => weekLabel(week.weekStart)).join(', ')}?`)) {
            targets.forEach((week) => updateWeek(week.weekStart, () => ({ days: {}, dayNotes: {}, dayNames: {} })));
        }
    };

    // Imports a CSV (the format of the export, e.g. edited in Google Sheets): each week in the file
    // replaces that week's plan. Then reloads the weeks shown.
    const importCsv = async (event) => {
        const file = event.target.files?.[0];
        event.target.value = '';
        if (!file || !window.confirm(`Import ${file.name}? Each week in the file replaces that week's plan.`)) {
            return;
        }
        setError(null);
        setLoading(true);
        let failed = 'Import failed';
        try {
            // Pending saves first, or they would overwrite the import.
            await Promise.all(Object.values(saveQueue.current));
            saveQueue.current = {};
            const { imported } = await api(`${apiUrl}/import`, {
                method: 'POST',
                headers: { 'Content-Type': 'text/csv' },
                body: await file.text(),
            });
            failed = 'Imported, but the weeks could not be reloaded';
            const shown = weeksRef.current;
            const body = await api(`${apiUrl}?from=${shown[0].weekStart}&weeks=${shown.length}`);
            setWeeks(() => body.weeks.map(normalizeWeek));
            // The reloaded weeks have them, and the chart reloads.
            setSavedAverages(new Map());
            setNotice(`Imported ${imported} week${imported === 1 ? '' : 's'}.`);
            // They may have been imported too.
            setChartVersion((version) => version + 1);
        } catch (e) {
            setError(`${failed}: ${e.message}`);
        } finally {
            setLoading(false);
        }
    };

    // Weeks are kept oldest first; prepend earlier or append later weeks.
    const loadMore = async (direction) => {
        setLoading(true);
        try {
            const from = direction === 'earlier'
                ? addWeeks(weeks[0].weekStart, -LOAD_MORE_WEEKS)
                : addWeeks(weeks[weeks.length - 1].weekStart, 1);
            const body = await api(`${apiUrl}?from=${from}&weeks=${LOAD_MORE_WEEKS}`);
            const loaded = body.weeks.map(normalizeWeek);
            setWeeks((current) => (direction === 'earlier' ? [...loaded, ...current] : [...current, ...loaded]));
        } catch (e) {
            setError(e.message);
        } finally {
            setLoading(false);
        }
    };

    const columnDefs = useMemo(() => [
        {
            headerName: compact ? 'Wk' : 'Week',
            field: 'weekStart',
            pinned: 'left',
            width: compact ? 52 : 85,
            cellClass: compact ? 'has-text-weight-bold px-1 is-clickable' : 'has-text-weight-bold is-clickable',
            headerClass: compact ? 'px-1' : undefined,
            cellRenderer: WeekCellRenderer,
            cellRendererParams: { compact },
            tooltipValueGetter: ({ data }) => data.name || undefined,
        },
        ...DAYS.map((day) => ({
            headerName: day,
            colId: day,
            minWidth: compact ? 28 : 65,
            flex: 1,
            editable: true,
            cellClass: compact ? 'is-flex is-align-items-center px-1' : 'is-flex is-align-items-center',
            headerClass: compact ? 'px-1' : undefined,
            valueGetter: ({ data }) => dayValue(data, day),
            equals: (a, b) => JSON.stringify(a ?? {}) === JSON.stringify(b ?? {}),
            cellRenderer: DayCellRenderer,
            cellRendererParams: {
                compact,
                // Dragging the corner of a day or selecting days doesn't open the popup.
                suppressMouseEventHandling: ({ event }) => isFillHandle(event) || isSelectClick(event),
            },
            tooltipValueGetter: dayTooltip,
            cellEditor: DayEditor,
            cellEditorParams: { compact },
            cellEditorPopup: true,
            cellEditorPopupPosition: 'under',
            // Tab moves between the inputs of the popup, not to the next cell; Enter in the notes adds a line.
            suppressKeyboardEvent: ({ editing, event }) => editing
                && (event.key === 'Tab' || (event.key === 'Enter' && event.target.tagName === 'TEXTAREA')),
        })),
        {
            headerName: 'Plan',
            colId: 'plan',
            width: compact ? 40 : 65,
            valueGetter: ({ data }) => round1(weekTotal(data.days)),
            valueFormatter: ({ value }) => (value > 0 ? `${value}` : ''),
            cellClass: compact ? 'has-text-weight-bold px-1' : 'has-text-weight-bold',
            headerClass: compact ? 'px-1' : undefined,
        },
        {
            headerName: compact ? 'Act' : 'Actual',
            colId: 'actual',
            width: compact ? 40 : 70,
            valueGetter: ({ data }) => data.actual?.totalMiles ?? null,
            valueFormatter: ({ value }) => (value === null ? '' : `${value}`),
            cellClass: compact ? 'px-1' : undefined,
            headerClass: compact ? 'px-1' : undefined,
        },
        ...(compact ? [] : [{
            headerName: touch ? '5 wk x̄' : '5 wk avg',
            headerTooltip: '5-week average',
            colId: 'average',
            width: 80,
            valueGetter: ({ data }) => data.fiveWeekAverage,
            valueFormatter: ({ value }) => (value === null ? '' : `${value}`),
            // The planned average: from the current week on, or without stats.
            cellClassRules: { 'has-text-grey': ({ data }) => data.averagePlanned },
            tooltipValueGetter: ({ data }) => (data.averagePlanned ? 'Planned 5-week average' : undefined),
        },
        {
            headerName: '±',
            headerTooltip: 'Change of the 5-week average from the week before',
            colId: 'diff',
            width: 55,
            valueGetter: ({ data }) => data.fiveWeekChange,
            valueFormatter: ({ value }) => (value === null ? '' : `${value > 0 ? '+' : ''}${value}`),
            cellClassRules: {
                'has-text-success': ({ value }) => value !== null && value >= 0,
                'has-text-danger': ({ value }) => value !== null && value < 0,
            },
        },
        // Tapped: the week's name and notes, to edit, in a popup.
        {
            headerName: 'Notes',
            field: 'notes',
            minWidth: 100,
            flex: 2,
            cellRenderer: NotesCellRenderer,
            tooltipValueGetter: ({ data }) => [data.name, data.notes].filter(Boolean).join('\n') || undefined,
            cellClass: 'is-clickable',
        }]),
    ], [compact, touch]);

    const rowClassRules = useMemo(() => ({ 'strava-plan-current-week': ({ data }) => data.weekStart === currentWeek }), [currentWeek]);

    // The grid doesn't change its row data (readOnlyEdit): an edited day becomes a new week object.
    const onCellEditRequest = ({ data, colDef, newValue }) => {
        updateWeek(data.weekStart, (week) => withDayValue(week, colDef.colId, newValue));
    };

    // The 5-week averages, also of the weeks of the chart: the change of the table's first week needs the
    // week before. The planned ones come from the plan API, the actual ones from the stats.
    const averages = useMemo(() => new Map(chartWeeks(loadedChartWeeks ?? [], weeks).map(withSavedAverage).map((week) => [
        week.weekStart,
        { plannedAverage: week.plannedAverage ?? null, actualAverage: week.actual?.fiveWeekAverage ?? null },
    ])), [loadedChartWeeks, weeks, withSavedAverage]);

    // Newest first, like the stats table. Each week with its 5-week average and its change from the week
    // before: the actual average of the weeks done, the planned one from the current week (in progress)
    // on; each falls back to the other.
    const rows = useMemo(() => {
        const shownAverage = (weekStart) => {
            const { actualAverage = null, plannedAverage = null } = averages.get(weekStart) ?? {};
            const planned = plannedAverage !== null && (weekStart >= currentWeek || actualAverage === null);
            return { average: planned ? plannedAverage : actualAverage, planned };
        };
        return weeks.toReversed().map((week) => {
            const { average, planned } = shownAverage(week.weekStart);
            const { average: previous } = shownAverage(addWeeks(week.weekStart, -1));
            return {
                ...week,
                fiveWeekAverage: average,
                averagePlanned: planned,
                fiveWeekChange: average === null || previous === null ? null : round1(average - previous),
            };
        });
    }, [weeks, averages, currentWeek]);
    const selection = rows.filter((week) => selectedWeeks.includes(week.weekStart));

    // Ctrl/⌘+click adds a day to / removes it from the selected days; Shift+click selects up to it.
    const selectCell = (cell, event) => {
        if (event.shiftKey && anchorCell.current) {
            setSelectedCells(cellsBetween(rows, anchorCell.current, cell));
            return;
        }
        anchorCell.current = cell;
        setSelectedCells((current) => (current.some((other) => isSameCell(other, cell))
            ? current.filter((other) => !isSameCell(other, cell))
            : [...current, cell]));
    };

    // Tapping a week adds it to / removes it from the selection; tapping a day edits it.
    const onCellClicked = ({ colDef, data, event, api: grid }) => {
        if (opensNotes(colDef)) {
            setNotesWeek(data);
            return;
        }
        if (isFillHandle(event)) {
            return;
        }
        const { weekStart } = data;
        if (isDay(colDef)) {
            const cell = { weekStart, day: colDef.colId };
            if (isSelectClick(event)) {
                // Saves an open popup; it would stay open otherwise.
                grid.stopEditing();
                selectCell(cell, event);
            } else {
                anchorCell.current = cell;
                setSelectedCells([]);
            }
            return;
        }
        if (colDef.field !== 'weekStart') {
            return;
        }
        setSelectedWeeks((current) => (current.includes(weekStart)
            ? current.filter((week) => week !== weekStart)
            : [...current, weekStart]));
    };

    // Where a copied week gets pasted: the selected weeks, else the weeks of the selected days, else the
    // focused week.
    const pasteTargets = (focused) => {
        const selectedDays = selectedCellsRef.current.map((cell) => cell.weekStart);
        let targets = [focused];
        if (selectedWeeksRef.current.includes(focused)) {
            targets = selectedWeeksRef.current;
        } else if (selectedDays.length > 0) {
            targets = selectedDays;
        }
        return weeksRef.current.toReversed().filter((week) => targets.includes(week.weekStart));
    };

    // Ctrl/⌘+C copies the focused day, or the focused week in the other columns. Ctrl/⌘+V pastes what was
    // copied last: a day into the selected days (or the focused day when none are), a week as above.
    // Escape unselects the days and forgets what was copied. Left alone in an open editor, where they
    // copy and paste text. Enter on notes opens them to edit.
    const onCellKeyDown = ({ event, data, colDef, api: grid }) => {
        // Not a held key: its repeats would close (Close has the focus) and open them again.
        if (event.key === 'Enter' && !event.repeat && opensNotes(colDef)) {
            setNotesWeek(data);
            return;
        }
        if (grid.getEditingCells().length > 0) {
            return;
        }
        if (event.key === 'Escape') {
            setSelectedCells([]);
            setCopied(null);
            setNotice(null);
            return;
        }
        // E.g. Ctrl+Shift+C opens the developer tools; a key held down pastes once.
        if (!(event.ctrlKey || event.metaKey) || event.shiftKey || event.altKey || event.repeat) {
            return;
        }
        const { weekStart } = data;
        const cell = isDay(colDef) ? { weekStart, day: colDef.colId } : null;
        const key = event.key.toLowerCase();
        if (key === 'c' && cell) {
            copyDay(cell);
        } else if (key === 'c') {
            const week = weeksRef.current.find((other) => other.weekStart === weekStart);
            if (week && hasPlan(week)) {
                copyWeek(week);
            }
        } else if (key === 'v' && copiedRef.current?.week) {
            const { week: source } = copiedRef.current;
            pasteWeeks(source, pasteTargets(weekStart).filter((week) => week.weekStart !== source.weekStart));
        } else if (key === 'v' && copiedRef.current) {
            const { cell: source, value } = copiedRef.current;
            const focused = cell ? [cell] : [];
            fillCells(source, value, selectedCellsRef.current.length > 0 ? selectedCellsRef.current : focused);
        }
    };

    // Dragging the corner of a day up or down copies it to the weeks on the way. The corner captures the
    // pointer, so all these events reach it (and no cell is clicked), wherever the pointer is.
    const onFillStart = (event) => {
        if (event.button !== 0 || !isFillHandle(event)) {
            return;
        }
        // Saves an open popup; it would stay open otherwise.
        gridRef.current.api.stopEditing();
        event.target.setPointerCapture(event.pointerId);
        const from = {
            weekStart: event.target.closest('.ag-row').getAttribute('row-id'),
            day: event.target.closest('[col-id]').getAttribute('col-id'),
        };
        setFill({ from, to: from });
    };

    const onFillMove = (event) => {
        // Without the button down, the end of the drag was missed.
        if (event.buttons === 0) {
            setFill(null);
            return;
        }
        const weekStart = weekAt(event);
        // Only a change of week renders again.
        setFill((current) => (!current || !weekStart || weekStart === current.to.weekStart
            ? current
            : { ...current, to: { ...current.to, weekStart } }));
    };

    const onFillEnd = (event) => {
        if (!fill) {
            return;
        }
        setFill(null);
        const value = valueOf(fill.from);
        // Empty when the day was cleared in its popup just before the drag.
        if (hasValue(value)) {
            const to = { ...fill.to, weekStart: weekAt(event) ?? fill.to.weekStart };
            fillCells(fill.from, value, cellsBetween(rows, fill.from, to));
        }
    };

    // The notes open as a modal dialog over the page; Escape, Close or a tap outside the box closes it
    // without saving.
    const notesOpen = notesWeek !== null;
    useEffect(() => {
        const dialog = notesDialog.current;
        if (!notesOpen || !dialog) {
            return undefined;
        }
        dialog.showModal();
        // Only a tap that starts outside the box too: selecting its text may end outside it.
        let downOutside = false;
        const onPointerDown = (event) => {
            downOutside = event.target === dialog;
        };
        const onPointerCancel = () => {
            downOutside = false;
        };
        const closeOutside = (event) => {
            if (downOutside && event.target === dialog) {
                dialog.close();
            }
            downOutside = false;
        };
        dialog.addEventListener('pointerdown', onPointerDown);
        dialog.addEventListener('pointercancel', onPointerCancel);
        dialog.addEventListener('click', closeOutside);
        return () => {
            dialog.removeEventListener('pointerdown', onPointerDown);
            dialog.removeEventListener('pointercancel', onPointerCancel);
            dialog.removeEventListener('click', closeOutside);
        };
    }, [notesOpen]);

    // Escape cancels the drag, and so does losing the corner (when its day is cleared).
    const dragging = fill !== null;
    useEffect(() => {
        if (!dragging) {
            return undefined;
        }
        const cancel = () => setFill(null);
        const onKeyDown = (event) => {
            if (event.key === 'Escape') {
                // Only the drag: the copied and selected days stay.
                event.stopPropagation();
                cancel();
            }
        };
        document.addEventListener('keydown', onKeyDown, true);
        document.addEventListener('lostpointercapture', cancel);
        return () => {
            document.removeEventListener('keydown', onKeyDown, true);
            document.removeEventListener('lostpointercapture', cancel);
        };
    }, [dragging]);

    // The full width of the page; the table below is narrower (a desktop's width).
    const chart = (
        <div className="container is-fluid px-0">
            <PlanChart
                weeks={shownChartWeeks}
                currentWeek={currentWeek}
                onNearStart={loadEarlierChartWeeks}
                // The table may have later weeks than the chart's own: more after those.
                onNearEnd={(visible) => loadLaterChartWeeks(visible, shownChartWeeks.at(-1)?.weekStart ?? null)}
            />
        </div>
    );

    // Until the weeks are loaded: the chart (the same element as below, so it stays), no spinner.
    if (weeks.length === 0) {
        return (
            <>
                {chart}
                {error && <div className="container is-max-desktop"><div className="notification is-danger">{error}</div></div>}
            </>
        );
    }

    const highlightedCells = fill ? cellsBetween(rows, fill.from, fill.to) : selectedCells;

    return (
        <>
            {chart}
            <div className="container is-max-desktop content pb-2">
                {error && <div className="notification is-danger is-light py-2">{error}</div>}
                <div className="is-flex is-align-items-center is-justify-content-space-between mb-3">
                    <span className="is-size-7 has-text-grey">
                        {notice ?? (compact
                            ? 'Tap a day to plan it, or a week to copy and paste it.'
                            : 'Click a day to plan it, or drag its corner up or down to copy it. Click a week to copy and paste it. Ctrl/⌘/Shift+click selects days; Ctrl/⌘+C, Ctrl/⌘+V copy and paste days or weeks.')}
                    </span>
                </div>
                <div className="has-text-centered pb-3">
                    <button type="button" className="button is-small" onClick={() => loadMore('later')} disabled={loading}>
                        Later weeks
                    </button>
                </div>
                {selection.length > 0 && (
                    <>
                        <WeekActionBar
                            selection={selection}
                            copied={copied?.week}
                            compact={compact}
                            onCopy={copyWeek}
                            onPaste={(targets) => pasteWeeks(copied.week, targets)}
                            onClear={clearWeeks}
                            onEditNotes={setNotesWeek}
                            onClose={() => setSelectedWeeks([])}
                        />
                        {/* Highlights the selected rows without redrawing the grid (which would close an open editor). */}
                        <style>
                            {`${selection.map((week) => `.strava-plan-grid .ag-row[row-id="${week.weekStart}"]`).join(', ')} { background-color: rgba(57, 135, 229, 0.28); }`}
                        </style>
                    </>
                )}
                {highlightedCells.length > 0 && (
                    <style>
                        {`${highlightedCells.map(cellSelector).join(', ')} { background-color: rgba(57, 135, 229, 0.28); }`}
                    </style>
                )}
                {copied?.cell && (
                    <style>
                        {`${cellSelector(copied.cell)} { outline: 2px dashed #3987e5; outline-offset: -2px; }`}
                    </style>
                )}
                <div
                    className="strava-plan-grid"
                    onPointerDown={onFillStart}
                    onPointerMove={onFillMove}
                    onPointerUp={onFillEnd}
                    onPointerCancel={() => setFill(null)}
                >
                    <AgGridReact
                        ref={gridRef}
                        theme={theme}
                        rowData={rows}
                        columnDefs={columnDefs}
                        defaultColDef={DEFAULT_COL_DEF}
                        getRowId={getRowId}
                        rowHeight={compact ? 44 : undefined}
                        rowClassRules={rowClassRules}
                        domLayout="autoHeight"
                        singleClickEdit
                        readOnlyEdit
                        stopEditingWhenCellsLoseFocus
                        popupParent={document.body}
                        tooltipShowDelay={300}
                        onCellEditRequest={onCellEditRequest}
                        onCellClicked={onCellClicked}
                        onCellKeyDown={onCellKeyDown}
                    />
                </div>
                <div className="has-text-centered py-4">
                    <button type="button" className="button" onClick={() => loadMore('earlier')} disabled={loading}>
                        Load more
                    </button>
                </div>
                <div className="buttons is-centered are-small">
                    <a
                        className="button is-small mb-0"
                        href={`${apiUrl}.csv?from=${weeks[0].weekStart}&weeks=${weeks.length}`}
                        title="Download the weeks shown as a CSV, to open in Google Sheets, Excel or Numbers"
                        download
                    >
                        <span className="icon"><i className="fas fa-file-arrow-down" /></span>
                        <span>Export</span>
                    </a>
                    <button
                        type="button"
                        className="button is-small mb-0"
                        title="Upload a CSV (e.g. the export, edited in a spreadsheet)"
                        onClick={() => importInput.current.click()}
                        disabled={loading}
                    >
                        <span className="icon"><i className="fas fa-file-arrow-up" /></span>
                        <span>Import</span>
                    </button>
                    <input ref={importInput} type="file" accept=".csv,text/csv" hidden onChange={importCsv} />
                    <a
                        className="button is-small mb-0"
                        href={`${apiUrl}/example.csv`}
                        title="Download a two-week example CSV to fill in and import"
                        download
                    >
                        <span className="icon"><i className="fas fa-file-csv" /></span>
                        <span>Example import</span>
                    </a>
                </div>
                {notesWeek && (
                    <dialog
                        ref={notesDialog}
                        className="strava-plan-notes"
                        aria-labelledby="strava-plan-notes-title"
                        onClose={() => setNotesWeek(null)}
                    >
                        <div className="box mb-0">
                            <div className="is-flex is-justify-content-space-between is-align-items-start mb-2">
                                <p id="strava-plan-notes-title" className="has-text-weight-semibold mb-0">
                                    Notes {weekLabel(notesWeek.weekStart)}
                                </p>
                                <button type="button" className="delete ml-3" aria-label="Close" onClick={() => notesDialog.current.close()} />
                            </div>
                            <WeekNotesEditor
                                week={notesWeek}
                                compact={compact}
                                onSave={(name, notes) => updateWeek(notesWeek.weekStart, () => ({ name, notes }))}
                                onClose={() => notesDialog.current.close()}
                            />
                        </div>
                    </dialog>
                )}
                {/* Room for the floating week bar, so it doesn't cover the last rows. */}
                {selection.length > 0 && <div style={{ height: '6rem' }} />}
            </div>
        </>
    );
}
