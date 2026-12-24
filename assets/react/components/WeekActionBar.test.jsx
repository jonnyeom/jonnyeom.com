import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import React from 'react';
import { describe, expect, it, vi } from 'vitest';
import WeekActionBar from './WeekActionBar.jsx';

const week = (weekStart, days = { Mon: { Run: 5 } }, notes = null) => ({ weekStart, days, notes });

const renderBar = (props) => {
    const handlers = {
        onCopy: vi.fn(),
        onPaste: vi.fn(),
        onClear: vi.fn(),
        onEditNotes: vi.fn(),
        onClose: vi.fn(),
    };
    render(<WeekActionBar selection={[]} copied={null} compact={false} {...handlers} {...props} />);
    return handlers;
};

const button = (name) => screen.getByRole('button', { name });

describe('WeekActionBar', () => {
    it('copies the selected week', () => {
        const selected = week('2026-11-23');
        const { onCopy } = renderBar({ selection: [selected] });

        expect(screen.getByText('Week of 11.23')).toBeInTheDocument();
        expect(button('Paste')).toBeDisabled(); // Nothing copied yet.
        fireEvent.click(button('Copy'));
        expect(onCopy).toHaveBeenCalledWith(selected);
    });

    it("can't copy or clear a week without a plan", () => {
        renderBar({ selection: [week('2026-11-23', {})] });
        expect(button('Copy')).toBeDisabled();
        expect(button('Clear')).toBeDisabled();
    });

    it('pastes into every selected week except the copied one', () => {
        const copied = { weekStart: '2026-11-16', days: { Mon: { Run: 5 } } };
        const targets = [week('2026-11-30', {}), week('2026-11-23')];
        const { onPaste } = renderBar({ selection: [...targets, week('2026-11-16')], copied });

        expect(screen.getByText('3 weeks selected')).toBeInTheDocument();
        // Copy only acts on a single week.
        expect(screen.queryByRole('button', { name: 'Copy' })).not.toBeInTheDocument();

        fireEvent.click(button('Paste'));
        expect(onPaste).toHaveBeenCalledWith(targets);
    });

    it("can't paste a week onto itself", () => {
        renderBar({ selection: [week('2026-11-16')], copied: { weekStart: '2026-11-16', days: {} } });
        expect(button('Paste')).toBeDisabled();
    });

    it('clears only the selected weeks that have a plan', () => {
        const planned = week('2026-11-23');
        const { onClear } = renderBar({ selection: [week('2026-11-30', {}), planned] });

        fireEvent.click(button('Clear'));
        expect(onClear).toHaveBeenCalledWith([planned]);
    });

    it('titles a week with its name, which opens its name and notes', () => {
        const selected = { ...week('2026-11-23'), name: 'FTP build phase 1 week 4' };
        const { onEditNotes } = renderBar({ selection: [selected] });

        expect(screen.queryByText('Week of 11.23')).not.toBeInTheDocument();
        fireEvent.click(button('FTP build phase 1 week 4'));
        expect(onEditNotes).toHaveBeenCalledWith(selected);
    });

    it('opens the notes of the week on phones only', () => {
        const selected = week('2026-11-23', { Mon: { Run: 5 } }, 'Easy');
        const { onEditNotes } = renderBar({ selection: [selected], compact: true });
        fireEvent.click(button('Notes'));
        expect(onEditNotes).toHaveBeenCalledWith(selected);
        cleanup();

        // On computers the Notes column opens them.
        renderBar({ selection: [selected] });
        expect(screen.queryByRole('button', { name: 'Notes' })).not.toBeInTheDocument();
    });

    it('names the icon-only buttons on phones', () => {
        renderBar({ selection: [week('2026-11-23')], compact: true });
        // The title, a button too, is named by its text.
        expect(screen.getAllByRole('button').slice(1).map((element) => element.getAttribute('aria-label')))
            .toEqual(['Copy', 'Paste', 'Clear', 'Notes', 'Unselect the weeks']);
        expect(button('Clear')).toHaveTextContent('');
    });

    it('unselects the weeks', () => {
        const { onClose } = renderBar({ selection: [week('2026-11-23')] });
        fireEvent.click(button('Unselect the weeks'));
        expect(onClose).toHaveBeenCalled();
    });
});
