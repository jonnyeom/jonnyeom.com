import { useCallback, useEffect, useRef, useState } from 'react';
import {
    addWeeks,
    AVERAGE_WEEKS,
    CHART_WEEKS_AHEAD,
    CHART_WEEKS_BEFORE,
    chartLoadSize,
    normalizeWeek,
    weeksBetween,
} from '../plan.js';

// The most weeks the plan API lists in one call (StravaPlanApiController::MAX_WEEKS).
const MAX_WEEKS_PER_CALL = 156;

// Only the weeks shown need their 5-week averages: the 4 weeks before them are loaded too, not shown.
const HIDDEN_WEEKS = AVERAGE_WEEKS - 1;

/**
 * Loads the weeks of the chart from the plan API: from 10 weeks before the current week to 15 after it,
 * then more on demand (loadEarlier(visible), loadLater(visible, until)), and again whenever `version` changes (the weeks loaded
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

    // `count` weeks from `from`, in calls of at most MAX_WEEKS_PER_CALL weeks.
    const get = useCallback((from, count) => {
        const calls = [];
        for (let offset = 0; offset < count; offset += MAX_WEEKS_PER_CALL) {
            calls.push(fetch(`${apiUrl}?from=${addWeeks(from, offset)}&weeks=${Math.min(MAX_WEEKS_PER_CALL, count - offset)}`, {
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
            })
                .then((response) => (response.ok ? response.json() : Promise.reject(new Error(`${response.status}`))))
                .then((body) => body.weeks.map(normalizeWeek)));
        }
        // Settles once all calls have (a failed one isn't retried while the others still load).
        return Promise.allSettled(calls).then((results) => {
            const failed = results.find((result) => result.status === 'rejected');
            return failed ? Promise.reject(failed.reason) : results.flatMap((result) => result.value);
        });
    }, [apiUrl]);

    useEffect(() => {
        if (!currentWeek) {
            return;
        }
        const started = ++generation.current;
        loading.current = { earlier: false, later: false };
        reloading.current = true;
        // A reload: the weeks loaded so far.
        const before = loadedRef.current?.weeks.length ? loadedRef.current : null;
        const shownFrom = before?.shownFrom ?? addWeeks(currentWeek, -CHART_WEEKS_BEFORE);
        const from = before?.weeks[0].weekStart ?? addWeeks(shownFrom, -HIDDEN_WEEKS);
        const count = before?.weeks.length ?? HIDDEN_WEEKS + CHART_WEEKS_BEFORE + 1 + CHART_WEEKS_AHEAD;
        get(from, count).then((weeks) => {
            if (started === generation.current) {
                setLoaded({ weeks, shownFrom });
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

    // Loads more weeks before the first one shown, or after the last one (or after `until`, the last week
    // the chart shows, when the page has later weeks of its own): more than the `visible` weeks in view (see
    // chartLoadSize()). Once at a time each way.
    const load = useCallback((direction, visible, until = null) => {
        const current = loadedRef.current;
        if (!current?.weeks.length || loading.current[direction] || reloading.current) {
            return;
        }
        loading.current[direction] = true;
        const started = generation.current;
        const earlier = direction === 'earlier';
        const size = chartLoadSize(visible ?? 0);
        const last = current.weeks.at(-1).weekStart;
        const shownFrom = addWeeks(current.shownFrom, -size);
        const request = earlier
            ? get(addWeeks(shownFrom, -HIDDEN_WEEKS), size)
            : get(addWeeks(last, 1), size + Math.max(0, until === null ? 0 : weeksBetween(last, until)));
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

    const loadEarlier = useCallback((visible) => load('earlier', visible), [load]);
    const loadLater = useCallback((visible, until = null) => load('later', visible, until), [load]);

    return { weeks: loaded?.weeks ?? null, shownFrom: loaded?.shownFrom ?? null, loadEarlier, loadLater };
}
