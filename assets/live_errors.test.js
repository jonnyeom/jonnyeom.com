import { Application } from '@hotwired/stimulus';
import LiveController from '@symfony/ux-live-component';
import { fireEvent, waitFor } from '@testing-library/dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { listenForLiveErrors } from './live_errors.js';

const button = () => document.querySelector('button');

listenForLiveErrors(document);

describe('live components after a failed request', () => {
    let application;

    beforeEach(async () => {
        document.body.innerHTML = `
            <div data-controller="live" data-live-name-value="WeeklyStatsTable" data-live-url-value="/_components/WeeklyStatsTable"
                 data-live-props-value='{"@checksum":"x"}'>
                <button data-action="live#action" data-live-action-param="reset"
                        data-loading="action(reset)|addClass(is-loading)" class="button">Reset</button>
            </div>`;
        const connected = new Promise((resolve) => document.addEventListener('live:connect', resolve, { once: true }));
        application = Application.start();
        application.register('live', LiveController);
        await connected;
    });

    afterEach(() => {
        application.stop();
        document.getElementById('live-component-error')?.remove();
    });

    it('stops the spinner when the server answers with an error (e.g. a gateway timeout)', async () => {
        let respond;
        vi.spyOn(window, 'fetch').mockReturnValue(new Promise((resolve) => { respond = resolve; }));

        fireEvent.click(button());
        await waitFor(() => expect(button()).toHaveClass('is-loading'));

        respond(new Response('<html><body>504 Gateway Time-out</body></html>', { status: 504, headers: { 'Content-Type': 'text/html' } }));

        await waitFor(() => expect(button()).not.toHaveClass('is-loading'));
        // The error is still shown.
        expect(document.getElementById('live-component-error')).not.toBeNull();
    });
});
