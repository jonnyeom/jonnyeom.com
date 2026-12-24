import { Controller } from '@hotwired/stimulus';
import { getComponent } from '@symfony/ux-live-component';

/*
 * Refreshes the stats from Strava when the page opens, like a click on Refresh: the stored weeks
 * show at once, the fresh ones replace them when Strava answers.
 *
 * Reset clicked while that refresh runs: the live component sends it once the refresh is done (one
 * request at a time), so Reset spins at once and the refresh looks overridden: its spinner and
 * notice are hidden until Reset's answer is shown.
 *
 * <div data-controller="strava-refresh">{{ component('WeeklyStatsTable') }}</div>
 */
export default class extends Controller {
    connect() {
        const element = this.element.querySelector('[data-controller~="live"]');
        if (!element) {
            return;
        }

        // No live component (it didn't connect): the stored weeks stay, Refresh still works.
        getComponent(element)
            .then((component) => {
                let resetSent = false;
                component.on('request:started', ({ actions }) => {
                    resetSent = actions.some((action) => action.name === 'reset');
                });
                const resetDone = () => {
                    if (resetSent) {
                        resetSent = false;
                        this.element.classList.remove('is-resetting');
                    }
                };
                component.on('render:finished', resetDone);
                component.on('response:error', resetDone);

                return component.action('refresh');
            })
            .catch(() => {});
    }

    // Before live#action, on the Reset button.
    reset(event) {
        event.currentTarget.classList.add('is-loading');
        this.element.querySelector('[data-live-action-param="refresh"]')?.classList.remove('is-loading');
        this.element.classList.add('is-resetting');
    }
}
