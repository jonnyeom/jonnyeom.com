import {
    BarController,
    BarElement,
    CategoryScale,
    Chart,
    Legend,
    LinearScale,
    LineController,
    LineElement,
    PointElement,
    Tooltip,
} from 'chart.js';
import zoomPlugin from 'chartjs-plugin-zoom';
import React, { useEffect, useRef, useState } from 'react';
import {
    axisLabel,
    axisLevel,
    axisTicks,
    CHART_VIEW_WEEKS,
    CHART_VIEW_WEEKS_COMPACT,
    chartView,
    round1,
    weekLabel,
    weekLabelWithYear,
    weekTotal,
    zoomedView,
} from '../plan.js';
import useMediaQuery from './useMediaQuery.js';

Chart.register(BarController, BarElement, CategoryScale, Legend, LinearScale, LineController, LineElement, PointElement, Tooltip, zoomPlugin);

// Tooltips at the top of the chart, over the hovered week (like Chart.js's "Custom Tooltip Position"
// sample, at the top): a finger on the chart doesn't cover them. Chart.js picks the side that keeps them
// in the chart.
Tooltip.positioners.top = function top(items) {
    const position = Tooltip.positioners.average(items);
    if (position === false) {
        return false;
    }
    return { x: position.x, y: this.chart.chartArea.top, yAlign: 'top' };
};

// The miles axis goes up to at least this, higher only while a week with more is in view: its scale
// mostly stays the same while the chart pans and zooms.
const Y_MAX = 60;

// Zooming in no further than this many weeks, and out no further than this many (5 years): zoomed out
// over every week loaded, it would load more than those weeks before and after them, again at each zoom.
const MIN_VIEW_WEEKS = 4;
const MAX_VIEW_WEEKS = 260;

// Ctrl + scroll (a trackpad's pinch sends Ctrl): the weeks in view change by e^(pixels / this) (like a
// browser's pinch zoom), up to MAX_WHEEL_PIXELS a scroll (a mouse wheel's notch is often 100).
const WHEEL_PIXELS = 100;
const MAX_WHEEL_PIXELS = 24;

// A pinch zooms while the fingers are at least this far apart sideways.
const MIN_PINCH_PIXELS = 10;

// Panned or zoomed to within this many weeks of the first or last week: more are loaded.
const EDGE_WEEKS = 2;

/** Calls onNearStart / onNearEnd with the number of weeks in view when the chart shows its first or last weeks. */
const loadAtEdges = (chart, { onNearStart, onNearEnd }) => {
    const { min, max } = chart.scales.x;
    const visible = max - min + 1;
    if (min <= EDGE_WEEKS) {
        onNearStart?.(visible);
    }
    if (max >= chart.data.labels.length - 1 - EDGE_WEEKS) {
        onNearEnd?.(visible);
    }
};

// The tooltip would stay at its week's old place when the chart pans or zooms: hidden then (the next hover
// or tap shows it again).
const hideTooltip = (chart) => {
    chart.setActiveElements([]);
    chart.tooltip.setActiveElements([], { x: 0, y: 0 });
};

// Validated for contrast and colorblind separation on both the light and dark page backgrounds.
const COLOR_ACTUAL = '#3987e5';
const COLOR_PLAN = '#199e70';
const COLOR_MUTED = '#898781';
const COLOR_GRID = 'rgba(137, 135, 129, 0.25)';

// The 5-week averages: dark shades of their columns' colors; in dark mode light ones, which stand out on
// the dark background (at least 7:1 on either).
const AVERAGE_COLORS = {
    light: { actual: '#1c4f9c', planned: '#0b6146' },
    dark: { actual: '#9cc4f8', planned: '#5fd6a6' },
};

const legend = (averageColors) => [
    { label: 'Plan', color: COLOR_PLAN },
    { label: 'Actual', color: COLOR_ACTUAL },
    { label: 'Plan 5 wk avg', color: averageColors.planned, line: 'dashed' },
    { label: 'Actual 5 wk avg', color: averageColors.actual, line: 'solid' },
];

const BAR = {
    borderRadius: { topLeft: 4, topRight: 4 },
    borderSkipped: 'start',
    maxBarThickness: 16,
    categoryPercentage: 0.7,
    barPercentage: 0.9,
};

/**
 * Planned vs actual weekly miles (columns) and their 5-week averages (lines), oldest first: the chart of
 * the Plan and Progress pages. Shows 25 weeks (12 on phones), the current week a third in, until zoomed
 * (pinch, Ctrl + scroll or a trackpad's pinch, + and -) or panned (drag, arrow keys).
 *
 * Props: weeks (oldest first, from chartWeeks()), currentWeek, yMax (the miles axis goes up to at least
 * this, Y_MAX by default), onNearStart / onNearEnd (called with the number of weeks in view when panned or
 * zoomed to the first or last weeks, to load more).
 */
export default function PlanChart({ weeks, currentWeek, yMax = Y_MAX, onNearStart, onNearEnd }) {
    const canvasRef = useRef(null);
    const chartRef = useRef(null);
    // The weeks shown last: a zoomed view stays on its weeks when weeks are added or removed before them.
    const shownWeeksRef = useRef([]);
    // The latest onNearStart and onNearEnd, for the chart's handlers (the chart is made once).
    const nearEdgeRef = useRef({});
    // Reset is under way: its zoom goes through the view it was zoomed from, not to an edge.
    const resettingRef = useRef(false);
    useEffect(() => {
        nearEdgeRef.current = { onNearStart, onNearEnd };
    });
    // Zoomed or panned from the view it opened with: Reset shows.
    const [zoomed, setZoomed] = useState(false);
    const averageColors = AVERAGE_COLORS[useMediaQuery('(prefers-color-scheme: dark)') ? 'dark' : 'light'];
    const viewWeeks = useMediaQuery('(max-width: 768px)') ? CHART_VIEW_WEEKS_COMPACT : CHART_VIEW_WEEKS;

    useEffect(() => {
        const onPanOrZoomStart = ({ chart }) => hideTooltip(chart);
        // The last view within MAX_VIEW_WEEKS (see onZoom).
        let lastViewInLimit = null;
        const onViewChanged = ({ chart }) => {
            hideTooltip(chart);
            chart.update('none');
            setZoomed(chart.isZoomedOrPanned());
            if (!resettingRef.current) {
                loadAtEdges(chart, nearEdgeRef.current);
            }
        };
        chartRef.current = new Chart(canvasRef.current, {
            type: 'bar',
            data: { labels: [], datasets: [] },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                animation: { duration: 200 },
                // One tooltip listing every series of the hovered week.
                interaction: { mode: 'index', intersect: false },
                plugins: {
                    // Drawn in HTML above the chart.
                    legend: { display: false },
                    zoom: {
                        pan: { enabled: true, mode: 'x', onPanStart: onPanOrZoomStart, onPanComplete: onViewChanged },
                        zoom: {
                            mode: 'x',
                            // Pinch and Ctrl + scroll: zoomed below (followPinch, onWheel). The zoom's own moves
                            // at least a week on each side at each step: faster than the fingers.
                            wheel: { enabled: false },
                            pinch: { enabled: false },
                            onZoomStart: onPanOrZoomStart,
                            // No further out than MAX_VIEW_WEEKS (the zoom has no such limit of its own): back to
                            // the last view within it. (Around the middle, a zoom about the pointer near an edge
                            // would move the chart sideways at each zoom out.)
                            onZoom: ({ chart }) => {
                                const { min, max } = chart.scales.x;
                                if (max - min + 1 <= MAX_VIEW_WEEKS) {
                                    lastViewInLimit = { min, max };
                                } else if (lastViewInLimit) {
                                    chart.zoomScale('x', lastViewInLimit, 'none');
                                }
                            },
                            onZoomComplete: onViewChanged,
                        },
                        // The weeks there are (max set with the data), at least MIN_VIEW_WEEKS in view.
                        limits: { x: { min: 0, max: 0, minRange: MIN_VIEW_WEEKS - 1 } },
                    },
                    tooltip: {
                        position: 'top',
                        callbacks: {
                            label: (item) => (item.raw === null ? null : `${item.dataset.label}: ${item.raw} mi`),
                        },
                    },
                },
                scales: {
                    x: { grid: { display: false }, ticks: { color: COLOR_MUTED, maxRotation: 0, autoSkipPadding: 2 } },
                    y: {
                        position: 'right',
                        beginAtZero: true,
                        grid: { color: COLOR_GRID },
                        border: { display: false },
                        ticks: { color: COLOR_MUTED, maxTicksLimit: 5 },
                    },
                },
            },
        });

        // Zooms that follow the fingers 1:1: the week under them stays under them (zoomedView()). The weeks
        // in view are fractional while zooming, the chart shows them rounded.
        const chart = chartRef.current;
        const canvas = chart.canvas;
        const view = () => ({ start: chart.scales.x.min - 0.5, count: chart.scales.x.max - chart.scales.x.min + 1 });
        // Where clientX is along the chart: 0 at its left edge, 1 at its right.
        const at = (clientX) => {
            const { left, width } = chart.scales.x;
            return Math.min(Math.max((clientX - canvas.getBoundingClientRect().left - left) / width, 0), 1);
        };
        const zoomTo = (focus, atX, count) => {
            const next = zoomedView({ focus, at: atX, count, total: chart.data.labels.length, minCount: MIN_VIEW_WEEKS, maxCount: MAX_VIEW_WEEKS });
            if (next.min !== chart.scales.x.min || next.max !== chart.scales.x.max) {
                chart.zoomScale('x', { min: next.min, max: next.max }, 'none');
            }
            return next;
        };

        // Pinch: from the view, the fingers' distance and the week between them when the second finger
        // touched. One finger pans (the zoom plugin). Only a sideways pinch zooms (the weeks are
        // sideways), by the fingers' sideways distance.
        const touches = new Map();
        let pinch = null;
        const fingers = () => {
            const [a, b] = [...touches.values()];
            return { middle: (a.x + b.x) / 2, distance: Math.abs(a.x - b.x), sideways: Math.abs(a.x - b.x) >= Math.abs(a.y - b.y) };
        };
        const onPointerDown = (event) => {
            if (event.pointerType !== 'touch' || touches.size >= 2) {
                return;
            }
            touches.set(event.pointerId, { x: event.clientX, y: event.clientY });
            if (touches.size === 2 && chart.data.labels.length > 0) {
                hideTooltip(chart);
                const { start, count } = view();
                const { middle, distance, sideways } = fingers();
                pinch = sideways && distance >= MIN_PINCH_PIXELS
                    ? { focus: start + at(middle) * count, count, distance, shown: { min: chart.scales.x.min, max: chart.scales.x.max } }
                    : null;
            }
        };
        const followPinch = (event) => {
            if (!touches.has(event.pointerId)) {
                return;
            }
            touches.set(event.pointerId, { x: event.clientX, y: event.clientY });
            const { middle, distance } = pinch && touches.size === 2 ? fingers() : {};
            // Fingers (nearly) above each other: no zoom until they move apart again.
            if (distance >= MIN_PINCH_PIXELS) {
                // Weeks loaded before the view while pinching moved it (by index): the focus moves along.
                const { min, max } = chart.scales.x;
                const shift = min - pinch.shown.min;
                if (shift !== 0 && max - pinch.shown.max === shift) {
                    pinch.focus += shift;
                }
                pinch.shown = zoomTo(pinch.focus, at(middle), (pinch.count * pinch.distance) / distance);
            }
        };
        const onPointerUp = (event) => {
            if (!touches.delete(event.pointerId) || !pinch) {
                return;
            }
            pinch = null;
            onViewChanged({ chart });
        };

        // Ctrl + scroll: the fractional view goes on from scroll to scroll, until the chart shows another
        // (e.g. panned).
        let wheelView = null;
        let wheelEnd = null;
        const onWheel = (event) => {
            if (!event.ctrlKey || chart.data.labels.length === 0) {
                return;
            }
            event.preventDefault();
            hideTooltip(chart);
            if (wheelView?.min !== chart.scales.x.min || wheelView?.max !== chart.scales.x.max) {
                wheelView = view();
            }
            const lines = { [WheelEvent.DOM_DELTA_LINE]: 16, [WheelEvent.DOM_DELTA_PAGE]: canvas.clientHeight };
            const pixels = event.deltaY * (lines[event.deltaMode] ?? 1);
            const atX = at(event.clientX);
            wheelView = zoomTo(
                wheelView.start + atX * wheelView.count,
                atX,
                wheelView.count * Math.exp(Math.min(Math.max(pixels, -MAX_WHEEL_PIXELS), MAX_WHEEL_PIXELS) / WHEEL_PIXELS),
            );
            clearTimeout(wheelEnd);
            wheelEnd = setTimeout(() => onViewChanged({ chart }), 150);
        };

        const doc = canvas.ownerDocument;
        canvas.addEventListener('pointerdown', onPointerDown);
        doc.addEventListener('pointermove', followPinch);
        doc.addEventListener('pointerup', onPointerUp);
        doc.addEventListener('pointercancel', onPointerUp);
        canvas.addEventListener('wheel', onWheel, { passive: false });

        return () => {
            canvas.removeEventListener('pointerdown', onPointerDown);
            doc.removeEventListener('pointermove', followPinch);
            doc.removeEventListener('pointerup', onPointerUp);
            doc.removeEventListener('pointercancel', onPointerUp);
            canvas.removeEventListener('wheel', onWheel);
            clearTimeout(wheelEnd);
            chart.destroy();
        };
    }, []);

    useEffect(() => {
        const chart = chartRef.current;
        // Before the new weeks are in (it compares the scale with the zoom's).
        const zoomedIn = weeks.length > 0 && chart.isZoomedOrPanned();
        chart.data = {
            labels: weeks.map((week) => weekLabel(week.weekStart)),
            datasets: [
                {
                    type: 'line',
                    label: 'Plan 5 wk avg',
                    data: weeks.map((week) => week.plannedAverage ?? null),
                    borderColor: averageColors.planned,
                    backgroundColor: averageColors.planned,
                    borderWidth: 2,
                    borderDash: [5, 4],
                    pointRadius: 1.5,
                    pointHoverRadius: 3,
                    tension: 0,
                    order: 0,
                },
                {
                    type: 'line',
                    label: 'Actual 5 wk avg',
                    data: weeks.map((week) => week.actual?.fiveWeekAverage ?? null),
                    borderColor: averageColors.actual,
                    backgroundColor: averageColors.actual,
                    borderWidth: 2,
                    pointRadius: 1.5,
                    pointHoverRadius: 3,
                    tension: 0,
                    order: 1,
                },
                {
                    label: 'Plan',
                    data: weeks.map((week) => round1(weekTotal(week.days)) || null),
                    backgroundColor: COLOR_PLAN,
                    order: 2,
                    ...BAR,
                },
                {
                    label: 'Actual',
                    data: weeks.map((week) => week.actual?.totalMiles ?? null),
                    backgroundColor: COLOR_ACTUAL,
                    order: 3,
                    ...BAR,
                },
            ],
        };
        // The current week's label is bold (a tick's value is its week's index).
        const currentIndex = weeks.findIndex((week) => week.weekStart === currentWeek);
        chart.options.scales.x.ticks.font = (context) => ({ weight: context.tick?.value === currentIndex ? 'bold' : 'normal' });
        // The axis labels the weeks or the months, by how far it is zoomed (axisLevel()). The level is the
        // scale's ($axis), worked out with its ticks.
        chart.options.scales.x.afterBuildTicks = (scale) => {
            scale.$axis = axisLevel(scale.max - scale.min + 1, scale.width);
            scale.ticks = axisTicks(weeks, scale.min, scale.max, scale.$axis).map((value) => ({ value }));
        };
        chart.options.scales.x.ticks.callback = function label(value) {
            return weeks[value] ? axisLabel(weeks[value].weekStart, this.$axis?.level) : '';
        };
        chart.options.plugins.zoom.limits.x.max = Math.max(weeks.length - 1, 0);
        chart.options.scales.y.suggestedMax = yMax;
        // The axis labels the weeks without their year; the tooltip with it.
        chart.options.plugins.tooltip.callbacks.title = (items) => {
            const week = weeks[items[0]?.dataIndex];
            return week ? weekLabelWithYear(week.weekStart) : '';
        };

        // The view: viewWeeks weeks around the current one, again for each change of the weeks (e.g. older
        // stats loaded), until zoomed or panned. Then on the same weeks, also when weeks are added or
        // removed before them: the scale's min and max are indexes. Moved through the zoom (zoomScale()),
        // which keeps its view only while the scale has the min and max it gave it.
        const previous = shownWeeksRef.current;
        shownWeeksRef.current = weeks;
        const x = chart.options.scales.x;
        if (!zoomedIn && weeks.length > 0) {
            Object.assign(x, chartView(weeks, currentWeek, viewWeeks));
        }
        // Without animation: the weeks change as they are loaded (also while panning) and edited.
        chart.update('none');
        if (zoomedIn) {
            const anchor = Math.min(Math.max(Math.round(x.min), 0), previous.length - 1);
            const now = weeks.findIndex((week) => week.weekStart === previous[anchor]?.weekStart);
            if (now >= 0 && now !== anchor) {
                chart.zoomScale('x', { min: x.min + now - anchor, max: x.max + now - anchor }, 'none');
            }
        }
    }, [weeks, currentWeek, averageColors, viewWeeks, yMax]);

    // Back to viewWeeks weeks around the current one (the zoom's own reset goes back to the view it was
    // first zoomed from, which may be of other weeks since).
    const reset = () => {
        const chart = chartRef.current;
        resettingRef.current = true;
        try {
            chart.resetZoom('none');
        } finally {
            resettingRef.current = false;
        }
        Object.assign(chart.options.scales.x, chartView(shownWeeksRef.current, currentWeek, viewWeeks));
        chart.update('none');
        setZoomed(false);
    };

    // Arrow keys pan, + and - zoom, 0 resets. Not with Ctrl, ⌘ or Alt: e.g. Ctrl/⌘ + zooms the page.
    const onKeyDown = (event) => {
        const chart = chartRef.current;
        const actions = {
            ArrowLeft: () => chart.pan({ x: chart.chartArea.width / 5 }),
            ArrowRight: () => chart.pan({ x: -chart.chartArea.width / 5 }),
            '+': () => chart.zoom(1.25),
            '=': () => chart.zoom(1.25),
            '-': () => chart.zoom(0.8),
        };
        if (event.ctrlKey || event.metaKey || event.altKey) {
            return;
        }
        if (event.key === '0') {
            event.preventDefault();
            reset();
        } else if (actions[event.key]) {
            event.preventDefault();
            hideTooltip(chart);
            actions[event.key]();
            setZoomed(chart.isZoomedOrPanned());
            loadAtEdges(chart, nearEdgeRef.current);
        }
    };

    return (
        <>
            <div className="is-flex is-justify-content-flex-end is-align-items-center is-flex-wrap-wrap is-size-7 mb-1" style={{ gap: '0.25rem 1rem', color: COLOR_MUTED }}>
                {legend(averageColors).map(({ label: name, color, line }) => (
                    <span key={name} className="is-flex is-align-items-center" style={{ gap: '0.375rem' }}>
                        <span
                            aria-hidden="true"
                            style={line
                                ? { width: 14, height: 0, borderTop: `2px ${line} ${color}` }
                                : { width: 10, height: 10, background: color, borderRadius: 2 }}
                        />
                        {name}
                    </span>
                ))}
            </div>
            {/* oxlint-disable-next-line jsx-a11y/no-noninteractive-element-interactions -- a focusable chart region: its keys pan and zoom (aria-label). */}
            <section
                className="strava-weekly-chart"
                // Focusable, for its keys (see onKeyDown).
                tabIndex={0}
                aria-label="Weekly mileage chart: arrow keys pan, + and - zoom, 0 resets"
                onKeyDown={onKeyDown}
            >
                <canvas
                    ref={canvasRef}
                    // oxlint-disable-next-line jsx-a11y/prefer-tag-over-role -- Chart.js draws on a canvas; role="img" + aria-label describes it.
                    role="img"
                    aria-label={`Planned and actual weekly miles and their 5-week averages for ${weeks.length} weeks. The table below lists the values.`}
                />
            </section>
            {/* Right below the chart; as tall without the button, so the page doesn't move when it shows. */}
            <div className="strava-weekly-chart__below mb-4">
                {zoomed && (
                    <button type="button" className="button is-small is-text px-1 py-0" onClick={reset}>
                        Reset zoom
                    </button>
                )}
            </div>
        </>
    );
}
