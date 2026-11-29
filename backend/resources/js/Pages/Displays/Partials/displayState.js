// What a display row shows as its status: the room's state from useRoomDay, in the design
// system's status names (colour plus word), with a failed calendar sync as the one extra case.
const tones = { free: 'available', busy: 'reserved', checkin: 'checkin', attention: 'checkin', offline: 'offline' };

// Full class names, so Tailwind sees them.
const text = { available: 'text-available-text', reserved: 'text-reserved-text', checkin: 'text-checkin-text', offline: 'text-ink-3' };
const fill = { available: 'bg-available', reserved: 'bg-reserved', checkin: 'bg-checkin', offline: 'bg-offline' };

export function displayState(display) {
    const state = display.state;
    let view;

    if (display.status === 'error') {
        view = { tone: 'checkin', label: 'Sync failed', detail: 'reconnect the calendar, then resume', problem: 0 };
    } else {
        view = { tone: tones[state.key] ?? 'offline', label: state.label, detail: state.detail || '', problem: state.key === 'attention' ? 1 : null };
    }

    return { ...view, meeting: state.meeting || '', text: text[view.tone], fill: fill[view.tone] };
}

// The tablets of a display as one state, for the Devices column: online when any of them is.
export function deviceState(display) {
    const devices = display.devices ?? (display.device ? [display.device] : []);
    if (!devices.length) return { tone: 'none', label: 'No tablet', detail: 'not paired yet' };
    const online = devices.filter((d) => d.online).length;
    const count = devices.length > 1 ? `, ${online} of ${devices.length}` : '';
    if (online) return { tone: 'available', label: `Online${count}`, detail: display.lastSync ? `synced ${display.lastSync}` : '' };
    const seen = devices.map((d) => d.lastSeen).find(Boolean);
    return { tone: 'offline', label: 'Offline', detail: seen ? `last seen ${seen}` : '' };
}
