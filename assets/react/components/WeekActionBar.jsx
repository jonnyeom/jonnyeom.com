import React from 'react';
import { hasPlan, weekLabel } from '../plan.js';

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
 * copied week into every selected week, clear them, open the name and notes of a single week (its title; on
 * phones, with no Notes column, also a Notes button). Only rendered while weeks
 * are selected; it floats at the bottom of the screen, so it doesn't move the grid and stays in
 * reach while scrolling.
 */
export default function WeekActionBar({ selection, copied, compact, onCopy, onPaste, onClear, onEditNotes, onClose }) {
    const week = selection.length === 1 ? selection[0] : null;

    const isSource = (candidate) => copied?.weekStart === candidate.weekStart;
    const pasteTargets = selection.filter((candidate) => !isSource(candidate));
    const clearTargets = selection.filter(hasPlan);

    const title = week ? (week.name || `Week of ${weekLabel(week.weekStart)}`) : `${selection.length} weeks selected`;

    return (
        <div className="strava-plan-actions box px-3 py-2">
            <div className="is-flex is-align-items-center is-flex-wrap-wrap" style={{ gap: '0.5rem' }}>
                {/* A single week's title (its name, if any) opens its name and notes. */}
                {week ? (
                    // Looks like the text title: a plain button, without Bulma's button styles.
                    <button
                        type="button"
                        className="has-text-weight-semibold is-clickable mr-auto"
                        style={{
                            minWidth: 0,
                            maxWidth: '100%',
                            display: 'flex',
                            padding: 0,
                            border: 0,
                            background: 'none',
                            color: 'inherit',
                            fontFamily: 'inherit',
                            fontSize: 'inherit',
                            lineHeight: 'inherit',
                        }}
                        title="Edit the name and notes"
                        onClick={() => onEditNotes(week)}
                    >
                        <span style={{ overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap' }}>{title}</span>
                    </button>
                ) : (
                    <span className="has-text-weight-semibold mr-auto">{title}</span>
                )}
                <div className="buttons are-small mb-0 is-flex-wrap-nowrap" style={{ gap: '0.25rem' }}>
                    {week && (
                        <BarButton label="Copy" icon="copy" onClick={() => onCopy(week)} disabled={!hasPlan(week)} active={isSource(week)} />
                    )}
                    <BarButton label="Paste" icon="paste" onClick={() => onPaste(pasteTargets)} disabled={!copied || pasteTargets.length === 0} />
                    <BarButton label="Clear" icon="eraser" iconOnly={compact} onClick={() => onClear(clearTargets)} disabled={clearTargets.length === 0} />
                    {week && compact && <BarButton label="Notes" icon="note-sticky" iconOnly onClick={() => onEditNotes(week)} />}
                    <BarButton label="Unselect the weeks" icon="xmark" iconOnly onClick={onClose} />
                </div>
            </div>
        </div>
    );
}
