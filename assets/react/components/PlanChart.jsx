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
import { CHART_VIEW_WEEKS, CHART_VIEW_WEEKS_COMPACT, chartView, round1, weekLabel, weekTotal } from '../plan.js';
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

// Zooming in no further than this many weeks.
const MIN_VIEW_WEEKS = 4;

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

const legend = (averageColors, planLabel) => [
    { label: planLabel, color: COLOR_PLAN },
    { label: 'Actual', color: COLOR_ACTUAL },
    { label: `${planLabel} 5 wk avg`, color: averageColors.planned, line: 'dashed' },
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
 * the Plan and Progress pages. Opens showing 25 weeks (12 on phones), the current week a third in; zooms
 * (pinch, Ctrl/⌘ + scroll, + and -) and pans (drag, arrow keys) to the others.
 *
 * Props: weeks (oldest first, from chartWeeks()), currentWeek, planLabel (of the planned miles, "Planned"
 * by default).
 */
export default function PlanChart({ weeks, currentWeek, planLabel = 'Planned' }) {
    const canvasRef = useRef(null);
    const chartRef = useRef(null);
    const viewSetRef = useRef(false);
    // Zoomed or panned from the view it opened with: Reset shows.
    const [zoomed, setZoomed] = useState(false);
    const averageColors = AVERAGE_COLORS[useMediaQuery('(prefers-color-scheme: dark)') ? 'dark' : 'light'];
    const viewWeeks = useMediaQuery('(max-width: 768px)') ? CHART_VIEW_WEEKS_COMPACT : CHART_VIEW_WEEKS;

    useEffect(() => {
        // The tooltip would stay at its week's old place: hidden while panning or zooming, and after (the
        // next hover or tap shows it again).
        const hideTooltip = ({ chart }) => {
            chart.setActiveElements([]);
            chart.tooltip.setActiveElements([], { x: 0, y: 0 });
        };
        const onViewChanged = ({ chart }) => {
            hideTooltip({ chart });
            chart.update('none');
            setZoomed(chart.isZoomedOrPanned());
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
                        pan: { enabled: true, mode: 'x', onPanStart: hideTooltip, onPanComplete: onViewChanged },
                        zoom: {
                            mode: 'x',
                            // Ctrl/⌘: scrolling the page over the chart still scrolls it (a trackpad's pinch sends Ctrl).
                            wheel: { enabled: true, modifierKey: 'ctrl' },
                            pinch: { enabled: true },
                            onZoomStart: hideTooltip,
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

        return () => chartRef.current?.destroy();
    }, []);

    useEffect(() => {
        const chart = chartRef.current;
        chart.data = {
            labels: weeks.map((week) => weekLabel(week.weekStart)),
            datasets: [
                {
                    type: 'line',
                    label: `${planLabel} 5 wk avg`,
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
                    label: planLabel,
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
        chart.options.plugins.zoom.limits.x.max = Math.max(weeks.length - 1, 0);

        // Opens showing viewWeeks weeks around the current one; then the view is the zoom's (kept when the
        // weeks change, e.g. a week of the plan is edited).
        if (!viewSetRef.current && weeks.length > 0) {
            viewSetRef.current = true;
            Object.assign(chart.options.scales.x, chartView(weeks, currentWeek, viewWeeks));
        }
        chart.update();
    }, [weeks, currentWeek, averageColors, planLabel, viewWeeks]);

    const reset = () => {
        chartRef.current.resetZoom();
        setZoomed(false);
    };

    // Arrow keys pan, + and - zoom, 0 resets.
    const onKeyDown = (event) => {
        const chart = chartRef.current;
        const actions = {
            ArrowLeft: () => chart.pan({ x: chart.chartArea.width / 5 }),
            ArrowRight: () => chart.pan({ x: -chart.chartArea.width / 5 }),
            '+': () => chart.zoom(1.25),
            '=': () => chart.zoom(1.25),
            '-': () => chart.zoom(0.8),
            0: () => chart.resetZoom(),
        };
        if (actions[event.key]) {
            event.preventDefault();
            actions[event.key]();
            setZoomed(chart.isZoomedOrPanned());
        }
    };

    return (
        <>
            <div className="is-flex is-justify-content-flex-end is-align-items-center is-flex-wrap-wrap is-size-7 mb-1" style={{ gap: '0.25rem 1rem', color: COLOR_MUTED }}>
                {zoomed && (
                    <button type="button" className="button is-small is-text py-0 mr-auto" onClick={reset}>
                        Reset zoom
                    </button>
                )}
                {legend(averageColors, planLabel).map(({ label: name, color, line }) => (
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
                className="strava-weekly-chart mb-5"
                // Focusable, for its keys (see onKeyDown).
                tabIndex={0}
                aria-label="Weekly mileage chart: arrow keys pan, + and - zoom, 0 resets"
                onKeyDown={onKeyDown}
            >
                <canvas
                    ref={canvasRef}
                    // oxlint-disable-next-line jsx-a11y/prefer-tag-over-role -- Chart.js draws on a canvas; role="img" + aria-label describes it.
                    role="img"
                    aria-label={`${planLabel} and actual weekly miles and their 5-week averages for ${weeks.length} weeks. The table below lists the values.`}
                />
            </section>
        </>
    );
}
