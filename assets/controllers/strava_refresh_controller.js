import { Controller } from '@hotwired/stimulus';
import { getComponent } from '@symfony/ux-live-component';

/*
 * Refreshes the stats from Strava when the page opens, like a click on Refresh: the stored weeks
 * show at once, the fresh ones replace them when Strava answers.
 *
 * <div data-controller="strava-refresh">{{ component('WeeklyStatsTable') }}</div>
 */
export default class extends Controller {
    async connect() {
        const element = this.element.querySelector('[data-controller~="live"]');
        if (!element) {
            return;
        }

        const component = await getComponent(element);
        component.action('refresh');
    }
}
