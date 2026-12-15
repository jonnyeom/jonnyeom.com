import { Application } from '@hotwired/stimulus';
import LiveController from '@symfony/ux-live-component';
import { waitFor } from '@testing-library/dom';
import { afterEach, describe, expect, it, vi } from 'vitest';
import StravaRefreshController from './strava_refresh_controller.js';

describe('strava-refresh', () => {
    let application;

    afterEach(() => {
        application.stop();
        vi.restoreAllMocks();
    });

    it('runs the Refresh action once when the page opens', async () => {
        const fetch = vi.spyOn(window, 'fetch').mockReturnValue(new Promise(() => {}));
        document.body.innerHTML = `
            <div data-controller="strava-refresh">
                <div data-controller="live" data-live-name-value="WeeklyStatsTable" data-live-url-value="/_components/WeeklyStatsTable"
                     data-live-props-value='{"@checksum":"x"}'></div>
            </div>`;

        application = Application.start();
        application.register('live', LiveController);
        application.register('strava-refresh', StravaRefreshController);

        await waitFor(() => expect(fetch).toHaveBeenCalledTimes(1));
        expect(String(fetch.mock.calls[0][0])).toContain('/_components/WeeklyStatsTable/refresh');
    });
});
