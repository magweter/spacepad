<?php

namespace Tests\Support\E2E;

use App\E2E\ProviderGateway;
use App\Models\Display;
use Illuminate\Support\Carbon;

/** Records what the fixture asks of a provider, and serves a fixed calendar. */
class FakeProviderGateway implements ProviderGateway
{
    public array $calls = [];

    /** @var array<string, array> organizer-side events by id */
    public array $own = [];

    /** @var array<int, array>|null the room's own view, when it differs from the organiser's (Outlook renames) */
    public ?array $room = null;

    public function create(Display $display, string $title, Carbon $start, Carbon $end, bool $allDay = false): string
    {
        $id = 'ev'.(count($this->own) + 1);
        $this->own[$id] = ['id' => $id, 'title' => $title, 'start' => $start->toIso8601String(), 'end' => $end->toIso8601String(), 'allDay' => $allDay];
        $this->calls[] = ['create', $title, $allDay];

        return $id;
    }

    public function get(Display $display, string $eventId): ?array
    {
        return $this->own[$eventId] ?? null;
    }

    public function update(Display $display, string $eventId, ?string $title, ?Carbon $start, ?Carbon $end): void
    {
        $this->calls[] = ['update', $eventId, $title];
        if ($title !== null) {
            $this->own[$eventId]['title'] = $title;
        }
    }

    public function delete(Display $display, string $eventId): void
    {
        $this->calls[] = ['delete', $eventId];
        unset($this->own[$eventId]);
    }

    public function list(Display $display, Carbon $from, Carbon $to): array
    {
        return $this->room ?? array_values($this->own);
    }

    public function listOwn(Display $display, Carbon $from, Carbon $to): array
    {
        return array_values($this->own);
    }
}
