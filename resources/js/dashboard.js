/*
 * Dashboard charts (P5-C). Loaded only by the student and administrator
 * dashboards, and only when there are figures to chart. Chart.js is bundled
 * locally by Vite; only the bar chart parts are registered.
 *
 * The data comes from the page's JSON block, which holds fixed labels and
 * aggregate counts only. Each canvas is decorative (aria-hidden): the
 * adjacent tables carry the same figures for assistive technology.
 */
import { BarController, BarElement, CategoryScale, Chart, Legend, LinearScale, Tooltip } from 'chart.js';

Chart.register(BarController, BarElement, CategoryScale, LinearScale, Tooltip, Legend);

const source = document.getElementById('sg-dashboard-chart-data');

if (source) {
    const data = JSON.parse(source.textContent);
    const styles = getComputedStyle(document.documentElement);
    const color = (token) => styles.getPropertyValue(token).trim();
    const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    Chart.defaults.font.family = styles.getPropertyValue('--bs-body-font-family').trim() || Chart.defaults.font.family;
    Chart.defaults.color = color('--sg-color-text-muted');

    const baseOptions = (stacked) => ({
        responsive: true,
        maintainAspectRatio: false,
        animation: reducedMotion ? false : { duration: 300 },
        plugins: {
            legend: { display: stacked, position: 'bottom' },
        },
        scales: {
            x: { stacked, grid: { display: false } },
            y: {
                stacked,
                beginAtZero: true,
                ticks: { precision: 0 },
                grid: { color: color('--sg-color-soft-border') },
            },
        },
    });

    const demonstrations = document.getElementById('sg-chart-demonstrations');

    if (demonstrations) {
        const [different, same, notCompared] = data.outcomeLabels;

        new Chart(demonstrations, {
            type: 'bar',
            data: {
                labels: data.byDemonstration.labels,
                datasets: [
                    { label: different, data: data.byDemonstration.different, backgroundColor: color('--sg-color-danger') },
                    { label: same, data: data.byDemonstration.same, backgroundColor: color('--sg-color-success') },
                    { label: notCompared, data: data.byDemonstration.notCompared, backgroundColor: color('--sg-color-neutral') },
                ],
            },
            options: baseOptions(true),
        });
    }

    const activity = document.getElementById('sg-chart-activity');

    if (activity) {
        new Chart(activity, {
            type: 'bar',
            data: {
                labels: data.activity.labels,
                datasets: [
                    { label: 'Comparisons', data: data.activity.counts, backgroundColor: color('--sg-color-teal-deep') },
                ],
            },
            options: baseOptions(false),
        });
    }
}
