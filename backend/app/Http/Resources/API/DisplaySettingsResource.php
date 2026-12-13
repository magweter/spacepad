<?php

namespace App\Http\Resources\API;

use App\Models\Device;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class DisplaySettingsResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @param  Request  $request
     */
    public function toArray($request): array
    {
        return [
            'check_in_enabled' => $this->isCheckInEnabled(),
            'booking_enabled' => $this->isBookingEnabled(),
            'calendar_enabled' => $this->isCalendarEnabled(),
            'hide_admin_actions' => $this->isAdminActionsHidden(),
            'check_in_minutes' => $this->getCheckInMinutes(),
            'check_in_grace_period' => $this->getCheckInGracePeriod(),
            'text_available' => $this->getAvailableText(),
            'text_transitioning' => $this->getTransitioningText(),
            'text_reserved' => $this->getReservedText(),
            'text_checkin' => $this->getCheckInText(),
            'show_meeting_title' => $this->getShowMeetingTitle(),
            'logo_url' => $this->getLogoUrl(),
            'background_image_url' => $this->getBackgroundImageUrl(),
            'theme' => $this->getTheme(),
            'font_family' => $this->getFontFamily(),
            'font_size_room_name' => $this->getFontSize('room_name'),
            'font_size_clock' => $this->getFontSize('clock'),
            'font_size_title' => $this->getFontSize('title'),
            'font_size_details' => $this->getFontSize('details'),
            'font_size_buttons' => $this->getFontSize('buttons'),
            'font_size_toolbar' => $this->getFontSize('toolbar'),
            'font_size_calendar' => $this->getFontSize('calendar'),
            'cancel_permission' => $this->getCancelPermission(),
            'border_thickness' => $this->getBorderThickness(),

            // Feature flags
            'has_custom_booking' => $this->hasCustomBooking(),

            // Advertisement
            'advertisement_enabled' => $this->isAdvertisementEnabled(),
            'advertisement_image_url' => $this->isAdvertisementEnabled() ? $this->getAdvertisementImageUrl() : null,
            'advertisement_interval' => $this->getAdvertisementInterval(),
            'advertisement_duration' => $this->getAdvertisementDuration(),

            // Timeline widget
            'timeline_widget_enabled' => $this->isTimelineWidgetEnabled(),
            'timeline_widget_mode' => $this->getTimelineWidgetMode(),

            // Extend meeting
            'extend_enabled' => $this->isExtendEnabled(),

            // Organizer
            'show_organizer' => $this->isShowOrganizerEnabled(),

            // The location line of each meeting in the day schedule
            'show_meeting_location' => $this->getShowMeetingLocation(),

            // LED strips on the display's housing (Philips SICP, Qbic) follow the room state
            'led_enabled' => $this->isLedEnabled(),

            // Only the tablet assigned to this display gets the password of its LED API
            'led_password' => $this->when(
                $request->user() instanceof Device && $request->user()->display_id === $this->id,
                fn () => $this->getLedPassword(),
            ),
        ];
    }
}
