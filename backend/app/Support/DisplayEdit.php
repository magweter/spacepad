<?php

namespace App\Support;

use App\Models\Display;

/**
 * What the Edit details window needs for one display: the basics anyone who manages the display
 * can change, Pro or not (names, location, seats, calendar). The Displays page, the overview and
 * the Customize page all open the same window, so they all send this.
 *
 * Customize is the other half: how the display looks and behaves. Nothing here appears there as a
 * field, so every setting has one place.
 */
final class DisplayEdit
{
    /**
     * @param  array{location?: ?string, capacity?: ?int}|null  $suggestion  floor and seats the
     *                                                                       calendar provider has for the room, offered while the display has none
     */
    public static function payload(Display $display, ?array $suggestion = null): array
    {
        return [
            'name' => $display->name,
            'displayName' => $display->display_name,
            'location' => $display->location,
            'capacity' => $display->capacity,
            'url' => route('displays.update', $display),
            'calendar' => $display->calendar?->name,
            'calendarOptions' => route('displays.calendar.options', $display),
            'suggestion' => $suggestion,
        ];
    }
}
