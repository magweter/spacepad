// Sorting the display lists on the Displays page and the overview, from the same state the rows
// show (displayState). The choice is remembered per list in this browser (useRememberedRef).
import { deviceState, displayState } from './displayState';

export const SORT_OPTIONS = [
    { value: 'name', label: 'Name, A to Z' },
    { value: 'name-desc', label: 'Name, Z to A' },
    { value: 'attention', label: 'Needs attention first' },
    { value: 'free', label: 'Free first' },
    { value: 'busy', label: 'In use first' },
];
export const SORT_VALUES = SORT_OPTIONS.map((o) => o.value);

// Lower comes first.
const ranks = {
    free: { available: 0, reserved: 1, checkin: 2, offline: 3 },
    busy: { reserved: 0, available: 1, checkin: 2, offline: 3 },
};

// Needs attention: real problems first, in a fixed order. A sync that failed, a calendar that
// could not be read, a tablet that went offline, no data yet, then paused rooms; rooms that work
// come last (waiting for check-in is normal use, not a problem).
function problem(d) {
    const view = d.view ?? displayState(d);
    if (view.problem !== null && view.problem !== undefined) return view.problem;
    if (deviceState(d).tone === 'offline') return 2;
    if (view.label === 'No data yet') return 3;
    if (view.tone === 'offline') return 4;
    return 5;
}

const nameOf = (d) => String(d.edit?.name || d.name || '');
const byName = (a, b) => nameOf(a).localeCompare(nameOf(b), undefined, { sensitivity: 'base', numeric: true });

export function sortDisplays(displays, sort) {
    const list = [...displays];
    if (sort === 'name-desc') return list.sort((a, b) => byName(b, a));
    if (sort === 'attention') return list.sort((a, b) => problem(a) - problem(b) || byName(a, b));
    const rank = ranks[sort];
    if (!rank) return list.sort(byName);

    const tone = (d) => (d.view ?? displayState(d)).tone;
    return list.sort((a, b) => (rank[tone(a)] ?? 9) - (rank[tone(b)] ?? 9) || byName(a, b));
}
