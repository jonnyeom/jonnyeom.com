import { useCallback, useEffect, useRef, useState } from 'react';
import {
    addWeeks,
    AVERAGE_WEEKS,
    CHART_LOAD_EARLIER,
    CHART_LOAD_LATER,
    CHART_WEEKS_AHEAD,
    CHART_WEEKS_BEFORE,
    normalizeWeek,
    weeksBetween,
} from '../plan.js';

// The most weeks the plan API lists in one call (StravaPlanApiController::MAX_WEEKS).
const MAX_WEEKS_PER_CALL = 156;

// Only the weeks shown need their 5-week averages: the 4 weeks before them are loaded too, not shown.
const HIDDEN_WEEKS = AVERAGE_WEEKS - 1;

/**
 * Loads the weeks of the chart from the plan API: from 10 weeks before the current week to 15 after it,
 * then more on demand (loadEarlier(), loadLater(until)), and again whenever `version` changes (the weeks loaded
 * so far).
 *
 * Returns { weeks, shownFrom, loadEarlier, loadLater }: `weeks` oldest first, null until they are loaded,
 * [] when they could not be (the chart then shows what else it has; a failed reload keeps the weeks loaded
 * before); `shownFrom`, the first week to show (the ones before it are only for the averages).
 */
export default function useChartWeeks(apiUrl, currentWeek, version = 0) {
    const [loaded, setLoadedState] = useState(null);
    // The latest state, for loadEarlier() and loadLater(), which may run before the next render.
    const loadedRef = useRef(null);
    // Changed by each (re)load: what the loads before it started is dropped.
    const generation = useRef(0);
    const loading = useRef({ earlier: false, later: false });
    // A (re)load is under way: no loads more before or after it (the reload would replace them).
    const reloading = useRef(false);

    const setLoaded = useCallback((update) => {
        loadedRef.current = typeof update === 'function' ? update(loadedRef.current) : update;
        setLoadedState(loadedRef.current);
    }, []);

    const get = useCallback((from, count) => fetch(`${apiUrl}?from=${from}&weeks=${count}`, {
        credentials: 'same-origin',
        headers: { Accept: 'application/json' },
    })
        .then((response) => (response.ok ? response.json() : Promise.reject(new Error(`${response.status}`))))
        .then((body) => body.weeks.map(normalizeWeek)), [apiUrl]);

    useEffect(() => {
        if (!currentWeek) {
            return;
        }
        const started = ++generation.current;
        loading.current = { earlier: false, later: false };
        reloading.current = true;
        // A reload: the weeks loaded so far, in calls of at most MAX_WEEKS_PER_CALL weeks.
        const before = loadedRef.current?.weeks.length ? loadedRef.current : null;
        const shownFrom = before?.shownFrom ?? addWeeks(currentWeek, -CHART_WEEKS_BEFORE);
        const from = before?.weeks[0].weekStart ?? addWeeks(shownFrom, -HIDDEN_WEEKS);
        const count = before?.weeks.length ?? HIDDEN_WEEKS + CHART_WEEKS_BEFORE + 1 + CHART_WEEKS_AHEAD;
        const calls = [];
        for (let offset = 0; offset < count; offset += MAX_WEEKS_PER_CALL) {
            calls.push(get(addWeeks(from, offset), Math.min(MAX_WEEKS_PER_CALL, count - offset)));
        }
        Promise.all(calls).then((parts) => {
            if (started === generation.current) {
                setLoaded({ weeks: parts.flat(), shownFrom });
            }
        }, () => {
            // Keeps the weeks loaded before, if any.
            if (started === generation.current) {
                setLoaded((current) => current ?? { weeks: [], shownFrom });
            }
        }).finally(() => {
            if (started === generation.current) {
                reloading.current = false;
            }
        });
    // oxlint-disable-next-line react/exhaustive-effect-dependencies -- version is what reloads the weeks.
    }, [get, currentWeek, version, setLoaded]);

    // Loads CHART_LOAD_EARLIER more weeks before the first one shown, or CHART_LOAD_LATER after the last one
    // (or after `until`, the last week the chart shows, when the page has later weeks of its own); once at a
    // time each way.
    const load = useCallback((direction, until = null) => {
        const current = loadedRef.current;
        if (!current?.weeks.length || loading.current[direction] || reloading.current) {
            return;
        }
        loading.current[direction] = true;
        const started = generation.current;
        const earlier = direction === 'earlier';
        const shownFrom = addWeeks(current.shownFrom, -CHART_LOAD_EARLIER);
        const request = earlier
            ? get(addWeeks(shownFrom, -HIDDEN_WEEKS), CHART_LOAD_EARLIER)
            : get(
                addWeeks(current.weeks.at(-1).weekStart, 1),
                // At most what the API lists in one call; the next load goes on from there.
                Math.min(MAX_WEEKS_PER_CALL, CHART_LOAD_LATER + Math.max(0, until === null ? 0 : weeksBetween(current.weeks.at(-1).weekStart, until))),
            );
        request
            .then((more) => {
                if (started === generation.current) {
                    setLoaded((latest) => (earlier
                        ? { weeks: [...more, ...latest.weeks], shownFrom }
                        : { weeks: [...latest.weeks, ...more], shownFrom: latest.shownFrom }));
                }
            }, () => {
                // Tried again at the next pan or zoom to this edge.
            })
            .finally(() => {
                if (started === generation.current) {
                    loading.current[direction] = false;
                }
            });
    }, [get, setLoaded]);

    const loadEarlier = useCallback(() => load('earlier'), [load]);
    const loadLater = useCallback((until = null) => load('later', until), [load]);

    return { weeks: loaded?.weeks ?? null, shownFrom: loaded?.shownFrom ?? null, loadEarlier, loadLater };
}
