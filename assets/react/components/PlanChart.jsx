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
import React, { useEffect, useRef } from 'react';
import { noteLines, round1, weekLabel, weekTotal } from '../plan.js';
import useMediaQuery from './useMediaQuery.js';

Chart.register(BarController, BarElement, CategoryScale, Legend, LinearScale, LineController, LineElement, PointElement, Tooltip);

// Tooltips at the bottom of the chart, over the hovered week, like Chart.js's "Custom Tooltip Position"
// sample: they don't cover the lines, and a finger on the chart doesn't cover them. The chart is wider
// than its scrolled view: a week in the view's left third gets a tooltip to its right, in its right third
// one to its left, so the tooltip stays in view (Chart.js only keeps it in the canvas).
Tooltip.positioners.bottom = function bottom(items) {
    const position = Tooltip.positioners.average(items);
    if (position === false) {
        return false;
    }
    const { canvas, chartArea } = this.chart;
    const view = canvas.closest('.strava-weekly-chart')?.getBoundingClientRect();
    let xAlign = 'center';
    if (view && view.width > 0) {
        const x = position.x + canvas.getBoundingClientRect().left - view.left;
        if (x < view.width / 3) {
            xAlign = 'left';
        } else if (x > (view.width * 2) / 3) {
            xAlign = 'right';
        }
    }
    return { x: position.x, y: chartArea.bottom, xAlign, yAlign: 'bottom' };
};

// The notes in the tooltip: on phones shorter (and fewer) lines, so it fits the view and leaves some of
// the chart visible.
const NOTE_LINES = { length: 36, count: 5 };
const NOTE_LINES_COMPACT = { length: 28, count: 3 };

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
    { label: 'Planned', color: COLOR_PLAN },
    { label: 'Actual', color: COLOR_ACTUAL },
    { label: 'Planned 5 wk avg', color: averageColors.planned, line: 'dashed' },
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
 * the Plan and Progress pages. Scrolls horizontally, opening with the current week a third in; 25 weeks
 * are visible (12 on phones).
 *
 * Props: weeks (oldest first, from chartWeeks()), currentWeek.
 */
export default function PlanChart({ weeks, currentWeek }) {
    const containerRef = useRef(null);
    const canvasRef = useRef(null);
    const chartRef = useRef(null);
    const scrolledRef = useRef(false);
    const averageColors = AVERAGE_COLORS[useMediaQuery('(prefers-color-scheme: dark)') ? 'dark' : 'light'];
    const noteLineSize = useMediaQuery('(max-width: 768px)') ? NOTE_LINES_COMPACT : NOTE_LINES;

    useEffect(() => {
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
                    // Drawn in HTML above the chart, so it stays visible while the chart scrolls.
                    legend: { display: false },
                    tooltip: {
                        position: 'bottom',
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
                    label: 'Planned 5 wk avg',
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
                    label: 'Planned',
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
        // Below the miles: the week's notes (on phones the only place they show without editing).
        chart.options.plugins.tooltip.callbacks.footer = (items) => noteLines(weeks[items[0]?.dataIndex]?.notes, noteLineSize);
        chart.options.plugins.tooltip.footerFont = { weight: 'normal' };
        // The current week's label is bold.
        const currentIndex = weeks.findIndex((week) => week.weekStart === currentWeek);
        chart.options.scales.x.ticks.font = (context) => ({ weight: context.index === currentIndex ? 'bold' : 'normal' });
        chart.update();

        // Open scrolled to the current week, about a third from the left. From the size of the box: the
        // chart itself is resized later (by a ResizeObserver).
        const container = containerRef.current;
        if (!scrolledRef.current && currentIndex >= 0 && container) {
            scrolledRef.current = true;
            const inner = container.firstElementChild.getBoundingClientRect();
            const weekX = inner.left + (inner.width * (currentIndex + 0.5)) / weeks.length;
            const box = container.getBoundingClientRect();
            container.scrollBy({ left: weekX - (box.left + box.width / 3) });
        }
    }, [weeks, currentWeek, averageColors, noteLineSize]);

    return (
        <>
        <div className="is-flex is-justify-content-flex-end is-flex-wrap-wrap is-size-7 mb-1" style={{ gap: '0.25rem 1rem', color: COLOR_MUTED }}>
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
        <section
            ref={containerRef}
            className="strava-weekly-chart mb-5"
            // A scrollable region: focusable so it can be scrolled with the keyboard.
            tabIndex={0}
            aria-label="Weekly mileage chart, scroll for other weeks"
        >
            <div className="strava-weekly-chart__inner" style={{ '--chart-weeks': Math.max(weeks.length, 1) }}>
                <canvas
                    ref={canvasRef}
                    // oxlint-disable-next-line jsx-a11y/prefer-tag-over-role -- Chart.js draws on a canvas; role="img" + aria-label describes it.
                    role="img"
                    aria-label={`Planned and actual weekly miles and their 5-week averages for ${weeks.length} weeks. The table below lists the values.`}
                />
            </div>
        </section>
        </>
    );
}
