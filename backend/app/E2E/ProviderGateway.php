<?php

namespace App\E2E;

use App\Models\Display;
use Illuminate\Support\Carbon;

/**
 * What the end-to-end fixture does in a display's provider calendar, the way a colleague would
 * from Google Calendar or Outlook: meetings are organised by the connected account with the room
 * as a resource. Events are normalised to ['id', 'title', 'start', 'end', 'allDay'] (ISO 8601).
 */
interface ProviderGateway
{
    /** Creates a meeting organised by the account, with the room invited. Returns the organiser's event id. */
    public function create(Display $display, string $title, Carbon $start, Carbon $end, bool $allDay = false): string;

    /** The organiser's copy of a meeting, or null when it does not exist. */
    public function get(Display $display, string $eventId): ?array;

    public function update(Display $display, string $eventId, ?string $title, ?Carbon $start, ?Carbon $end): void;

    public function delete(Display $display, string $eventId): void;

    /** What the room's own calendar holds in the window: what the tablet will be shown. */
    public function list(Display $display, Carbon $from, Carbon $to): array;

    /** The organiser's meetings in the window, with ids that update() and delete() accept. */
    public function listOwn(Display $display, Carbon $from, Carbon $to): array;
}
