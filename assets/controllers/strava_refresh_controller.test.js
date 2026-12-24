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

    it('Reset clicked during the page-open refresh spins at once, then runs once the refresh is done', async () => {
        const component = (notice) => `
            <div data-controller="live" data-live-name-value="WeeklyStatsTable" data-live-url-value="/_components/WeeklyStatsTable"
                 data-live-props-value='{"@checksum":"x"}'>
                <span class="strava-notice">${notice}</span>
                <button data-action="live#action" data-live-action-param="refresh"
                        data-loading="action(refresh)|addClass(is-loading)" class="button">Refresh</button>
                <button data-action="strava-refresh#reset live#action" data-live-action-param="reset"
                        data-loading="action(reset)|addClass(is-loading)" class="button">Reset</button>
            </div>`;
        const rendered = (notice) => new Response(component(notice), {
            headers: { 'Content-Type': 'application/vnd.live-component+html' },
        });
        let answerRefresh;
        let answerReset;
        const fetch = vi.spyOn(window, 'fetch')
            .mockReturnValueOnce(new Promise((resolve) => { answerRefresh = resolve; }))
            .mockReturnValueOnce(new Promise((resolve) => { answerReset = resolve; }));
        document.body.innerHTML = `<div data-controller="strava-refresh">${component('')}</div>`;

        application = Application.start();
        application.register('live', LiveController);
        application.register('strava-refresh', StravaRefreshController);

        const wrapper = document.querySelector('[data-controller="strava-refresh"]');
        const button = (action) => document.querySelector(`[data-live-action-param="${action}"]`);
        await waitFor(() => expect(button('refresh')).toHaveClass('is-loading'));

        button('reset').click();

        expect(button('reset')).toHaveClass('is-loading');
        expect(button('refresh')).not.toHaveClass('is-loading');
        expect(wrapper).toHaveClass('is-resetting');

        // The refresh's answer is shown, then the queued Reset is sent: still resetting.
        answerRefresh(rendered('Updated with fresh Strava data'));
        await waitFor(() => expect(fetch).toHaveBeenCalledTimes(2));
        expect(String(fetch.mock.calls[1][0])).toContain('/_components/WeeklyStatsTable/reset');
        expect(wrapper).toHaveClass('is-resetting');
        expect(button('reset')).toHaveClass('is-loading');

        // Reset's answer is shown: done.
        answerReset(rendered(''));
        await waitFor(() => expect(wrapper).not.toHaveClass('is-resetting'));
        expect(button('reset')).not.toHaveClass('is-loading');
    });
});
