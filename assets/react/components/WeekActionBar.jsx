import React, { useState } from 'react';
import { hasPlan, inputSize, MAX_NAME_LENGTH, MAX_WEEK_NOTES_LENGTH, weekLabel } from '../plan.js';

const BarButton = ({ label, icon, iconOnly = false, onClick, disabled = false, active = false }) => (
    <button
        type="button"
        className={`button is-small mb-0${active ? ' is-link is-light' : ''}`}
        aria-label={label}
        onClick={onClick}
        disabled={disabled}
    >
        <span className="icon"><i className={`fas fa-${icon}`} /></span>
        {!iconOnly && <span>{label}</span>}
    </button>
);

/**
 * Bar acting on the selected weeks (tap / click weeks to select them): copy a week, paste the
 * copied week into every selected week, clear them, name and notes of a single week. Only rendered while weeks
 * are selected; it floats at the bottom of the screen, so it doesn't move the grid and stays in
 * reach while scrolling.
 */
export default function WeekActionBar({ selection, copied, compact, onCopy, onPaste, onClear, onSaveNotes, onClose }) {
    const week = selection.length === 1 ? selection[0] : null;
    // The parent gives the bar a key per selection, so this state starts fresh for each selection.
    const [notesOpen, setNotesOpen] = useState(false);
    const [notes, setNotes] = useState('');
    const [name, setName] = useState('');

    const isSource = (candidate) => copied?.weekStart === candidate.weekStart;
    const pasteTargets = selection.filter((candidate) => !isSource(candidate));
    const clearTargets = selection.filter(hasPlan);

    const title = week ? `Week of ${weekLabel(week.weekStart)}` : `${selection.length} weeks selected`;

    return (
        <div className="strava-plan-actions box px-3 py-2">
            <div className="is-flex is-align-items-center is-flex-wrap-wrap" style={{ gap: '0.5rem' }}>
                <span className="has-text-weight-semibold mr-auto">{title}</span>
                <div className="buttons are-small mb-0 is-flex-wrap-nowrap" style={{ gap: '0.25rem' }}>
                    {week && (
                        <BarButton label="Copy" icon="copy" onClick={() => onCopy(week)} disabled={!hasPlan(week)} active={isSource(week)} />
                    )}
                    <BarButton label="Paste" icon="paste" onClick={() => onPaste(pasteTargets)} disabled={!copied || pasteTargets.length === 0} />
                    <BarButton label="Clear" icon="eraser" iconOnly={compact} onClick={() => onClear(clearTargets)} disabled={clearTargets.length === 0} />
                    {week && (
                        <BarButton
                            label="Notes"
                            icon="note-sticky"
                            iconOnly={compact}
                            onClick={() => {
                                setNotes(week.notes ?? '');
                                setName(week.name ?? '');
                                setNotesOpen(!notesOpen);
                            }}
                            active={notesOpen}
                        />
                    )}
                    <BarButton label="Unselect the weeks" icon="xmark" iconOnly onClick={onClose} />
                </div>
            </div>
            {week && notesOpen && (
                <div className="mt-2">
                    <label className="is-sr-only" htmlFor="plan-week-name">Week name</label>
                    <input
                        id="plan-week-name"
                        className={`input${inputSize(compact)} mb-2`}
                        type="text"
                        maxLength={MAX_NAME_LENGTH}
                        placeholder="Name (e.g. FTP build phase 1 week 4)"
                        value={name}
                        onChange={(e) => setName(e.target.value)}
                    />
                    <textarea
                        className={`textarea${inputSize(compact)} mb-2`}
                        rows={3}
                        maxLength={MAX_WEEK_NOTES_LENGTH}
                        placeholder="Notes (e.g. long run Saturday, recovery week)"
                        value={notes}
                        onChange={(e) => setNotes(e.target.value)}
                    />
                    <div className="buttons is-right mb-0">
                        <button type="button" className="button is-small mb-0" onClick={() => setNotesOpen(false)}>Cancel</button>
                        <button
                            type="button"
                            className="button is-small is-link mb-0"
                            onClick={() => {
                                setNotesOpen(false);
                                if (notes !== (week.notes ?? '') || name !== (week.name ?? '')) {
                                    onSaveNotes(week, notes, name);
                                }
                            }}
                        >
                            Save notes
                        </button>
                    </div>
                </div>
            )}
        </div>
    );
}
