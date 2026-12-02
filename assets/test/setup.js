import '@testing-library/jest-dom/vitest';
import { cleanup } from '@testing-library/react';
import { afterEach } from 'vitest';

// jsdom has no matchMedia: no media query matches (desktop, light mode).
window.matchMedia = (media) => ({
    media,
    matches: false,
    addEventListener: () => {},
    removeEventListener: () => {},
});

// jsdom has no modal dialogs: showModal() and close() only toggle `open` (close() fires `close`).
HTMLDialogElement.prototype.showModal = function showModal() {
    this.open = true;
};
HTMLDialogElement.prototype.close = function close() {
    this.open = false;
    this.dispatchEvent(new Event('close'));
};

afterEach(() => {
    cleanup();
});
