<?php

namespace App\Models;

use App\Enums\DisplayStatus;
use App\Helpers\DisplaySettings;
use App\Services\ImageService;
use App\Traits\HasUlid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

class Display extends Model
{
    use HasFactory;
    use HasUlid;

    protected $fillable = [
        'user_id',
        'workspace_id',
        'display_profile_id',
        'name',
        'display_name',
        'location',
        'capacity',
        'calendar_id',
        'status',
        'paused_for_plan',
        'last_sync_at',
        'last_event_at',
    ];

    protected $casts = [
        'last_sync_at' => 'datetime',
        'last_event_at' => 'datetime',
        'capacity' => 'integer',
        'status' => DisplayStatus::class,
        'paused_for_plan' => 'boolean',
    ];

    public function calendar(): BelongsTo
    {
        return $this->belongsTo(Calendar::class, 'calendar_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class, 'workspace_id');
    }

    public function profile(): BelongsTo
    {
        return $this->belongsTo(DisplayProfile::class, 'display_profile_id');
    }

    public function eventSubscriptions(): HasMany
    {
        return $this->hasMany(EventSubscription::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(Event::class);
    }

    public function devices(): HasMany
    {
        return $this->hasMany(Device::class);
    }

    public function settings(): HasMany
    {
        return $this->hasMany(DisplaySetting::class);
    }

    public function boards(): BelongsToMany
    {
        return $this->belongsToMany(Board::class, 'board_displays')
            ->using(BoardDisplay::class)
            ->withTimestamps();
    }

    public function getStartTime(): Carbon
    {
        return now()->startOfDay();
    }

    public function getEndTime(): Carbon
    {
        return now()->endOfDay();
    }

    public function getEventsCacheKey(): string
    {
        return self::getEventsCacheKeyForDisplay($this->id);
    }

    public static function getEventsCacheKeyForDisplay(string $displayId): string
    {
        return "display:$displayId:events";
    }

    public function isDeactivated(): bool
    {
        return $this->status === DisplayStatus::DEACTIVATED;
    }

    /**
     * Whether the free plan paused this display (it keeps one display on), as opposed to someone
     * pausing it by hand. These come back by themselves once the workspace has Pro.
     */
    public function isPausedForPlan(): bool
    {
        return $this->isDeactivated() && $this->paused_for_plan;
    }

    public function updateLastEventAt(?Carbon $date = null): void
    {
        $this->update(['last_event_at' => $date ?? now()]);
    }

    public function updateLastSyncAt(?Carbon $date = null): void
    {
        $this->update(['last_sync_at' => $date ?? now()]);
    }

    // Display settings convenience methods
    public function isCheckInEnabled(): bool
    {
        return DisplaySettings::isCheckInEnabled($this);
    }

    public function isBookingEnabled(): bool
    {
        return DisplaySettings::isBookingEnabled($this);
    }

    public function hasCustomBooking(): bool
    {
        // Check if booking is enabled in settings
        if (! DisplaySettings::isBookingEnabled($this)) {
            return false;
        }

        return true;
    }

    public function setCheckInEnabled(bool $enabled): bool
    {
        return DisplaySettings::setCheckInEnabled($this, $enabled);
    }

    public function setBookingEnabled(bool $enabled): bool
    {
        return DisplaySettings::setBookingEnabled($this, $enabled);
    }

    public function getCheckInMinutes(): int
    {
        return DisplaySettings::getCheckInMinutes($this);
    }

    public function setCheckInMinutes(int $minutes): bool
    {
        return DisplaySettings::setCheckInMinutes($this, $minutes);
    }

    public function getCheckInGracePeriod(): int
    {
        return DisplaySettings::getCheckInGracePeriod($this);
    }

    public function setCheckInGracePeriod(int $minutes): bool
    {
        return DisplaySettings::setCheckInGracePeriod($this, $minutes);
    }

    public function isCalendarEnabled(): bool
    {
        return DisplaySettings::isCalendarEnabled($this);
    }

    public function setCalendarEnabled(bool $enabled): bool
    {
        return DisplaySettings::setCalendarEnabled($this, $enabled);
    }

    public function isTimelineWidgetEnabled(): bool
    {
        return DisplaySettings::isTimelineWidgetEnabled($this);
    }

    public function getTimelineWidgetMode(): string
    {
        return DisplaySettings::getTimelineWidgetMode($this);
    }

    public function setTimelineWidgetEnabled(bool $enabled): bool
    {
        return DisplaySettings::setTimelineWidgetEnabled($this, $enabled);
    }

    public function getAvailableText(): ?string
    {
        return DisplaySettings::getAvailableText($this);
    }

    public function getTransitioningText(): ?string
    {
        return DisplaySettings::getTransitioningText($this);
    }

    public function getReservedText(): ?string
    {
        return DisplaySettings::getReservedText($this);
    }

    public function getCheckInText(): ?string
    {
        return DisplaySettings::getCheckInText($this);
    }

    public function getLogoUrl(): ?string
    {
        return app(ImageService::class)->getLogoUrl($this);
    }

    public function getBackgroundImageUrl(): ?string
    {
        return app(ImageService::class)->getBackgroundImageUrl($this);
    }

    public function getShowMeetingTitle(): bool
    {
        return DisplaySettings::getShowMeetingTitle($this);
    }

    public function getFontFamily(): string
    {
        return DisplaySettings::getFontFamily($this);
    }

    public function getTheme(): string
    {
        return DisplaySettings::getTheme($this);
    }

    public function getFontSize(string $element): string
    {
        return DisplaySettings::getFontSize($this, $element);
    }

    public function isAdminActionsHidden(): bool
    {
        return DisplaySettings::isAdminActionsHidden($this);
    }

    public function getCancelPermission(): string
    {
        return DisplaySettings::getCancelPermission($this);
    }

    public function getBorderThickness(): string
    {
        return DisplaySettings::getBorderThickness($this);
    }

    public function isAdvertisementEnabled(): bool
    {
        return DisplaySettings::isAdvertisementEnabled($this);
    }

    public function setAdvertisementEnabled(bool $enabled): bool
    {
        return DisplaySettings::setAdvertisementEnabled($this, $enabled);
    }

    public function getAdvertisementImageUrl(): ?string
    {
        return app(ImageService::class)->getAdvertisementImageUrl($this);
    }

    public function getAdvertisementInterval(): int
    {
        return DisplaySettings::getAdvertisementInterval($this);
    }

    public function getAdvertisementDuration(): int
    {
        return DisplaySettings::getAdvertisementDuration($this);
    }

    public function isExtendEnabled(): bool
    {
        return DisplaySettings::isExtendEnabled($this);
    }

    public function setExtendEnabled(bool $enabled): bool
    {
        return DisplaySettings::setExtendEnabled($this, $enabled);
    }

    public function isShowOrganizerEnabled(): bool
    {
        return DisplaySettings::isShowOrganizerEnabled($this);
    }

    public function setShowOrganizerEnabled(bool $enabled): bool
    {
        return DisplaySettings::setShowOrganizerEnabled($this, $enabled);
    }

    public function getShowMeetingLocation(): bool
    {
        return DisplaySettings::getShowMeetingLocation($this);
    }

    public function setShowMeetingLocation(bool $show): bool
    {
        return DisplaySettings::setShowMeetingLocation($this, $show);
    }

    public function isLedEnabled(): bool
    {
        return DisplaySettings::isLedEnabled($this);
    }

    public function setLedEnabled(bool $enabled): bool
    {
        return DisplaySettings::setLedEnabled($this, $enabled);
    }

    public function getLedPassword(): ?string
    {
        return DisplaySettings::getLedPassword($this);
    }
}
