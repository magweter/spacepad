import 'dart:async';
import 'dart:io';
import 'dart:math';

import 'package:get/get.dart';
import 'package:spacepad/models/calendar_outage.dart';
import 'package:spacepad/models/display_block.dart';
import 'package:intl/intl.dart' show DateFormat;
import 'package:spacepad/components/toast.dart';
import 'package:spacepad/exceptions/api_exception.dart';
import 'package:spacepad/models/event_model.dart';
import 'package:spacepad/models/display_data_model.dart';
import 'package:spacepad/models/event_status.dart';
import 'package:spacepad/services/display_service.dart';
import 'package:spacepad/services/led_service.dart';
import 'package:spacepad/models/led_color.dart';
import 'package:spacepad/services/auth_service.dart';
import 'package:spacepad/pages/display_page.dart';
import 'package:spacepad/models/device_model.dart';
import 'package:spacepad/models/display_model.dart';
import 'package:spacepad/models/display_settings_model.dart';
import 'package:flutter/material.dart';
import 'package:spacepad/components/custom_booking_modal.dart';
import 'package:spacepad/components/glass_theme.dart';

class DashboardController extends GetxController {
  final RxBool loading = RxBool(true);
  final RxList<EventModel> events = RxList();
  final Rx<DateTime> time = Rx<DateTime>(DateTime.now());
  final RxString displayId = RxString('');

  // Global variables for device, display, and settings
  DeviceModel? globalCurrentDevice;
  DisplayModel? globalDisplay;
  final Rx<DisplaySettingsModel?> globalSettings = Rx<DisplaySettingsModel?>(null);
  
  // Reactive font family for UI updates
  final RxString currentFontFamily = RxString('Inter');
  
  Timer? _clock;
  Timer? _dataTimer;

  // Poll cadence. Each tick picks a fresh random offset inside this window instead of
  // running on a fixed 60s period, because a fleet that all lost the server at the same
  // moment (a reboot, a network blip) otherwise comes back in lockstep and keeps arriving
  // in the same second of every minute from then on.
  static const int _pollMinSeconds = 55;
  static const int _pollJitterSeconds = 10;

  // Backoff after a failed fetch. Without it an unreachable server keeps getting hit once
  // a minute by every tablet in the building for as long as it stays down.
  static const int _pollBackoffCapSeconds = 600;
  int _consecutiveFailures = 0;

  // Set when polling is torn down for good (room switch, dispose), so a fetch that is
  // already in flight does not schedule another round after its timer was cancelled.
  bool _pollingStopped = false;

  final Random _random = Random();

  // Track refresh state to prevent spamming
  final RxBool isRefreshing = RxBool(false);
  DateTime? _lastRefreshTime;
  static const int _refreshCooldownSeconds = 3;

  // Stale data indicator
  final RxBool isDataStale = RxBool(false);

  /// The server answers, but cannot read the room's calendar, and the grace period still keeps the
  /// last known meetings on screen. Lets the stale label say so, so an admin looks at the calendar
  /// connection in the portal rather than at the network.
  final RxBool isCalendarUnavailable = RxBool(false);
  final RxBool isOffline = RxBool(false);
  final RxBool isServerUnreachable = RxBool(false);

  /// Set when the server says this display is paused or waiting for Pro. The screen then says so
  /// instead of showing the last known room data, which would no longer be true.
  final Rx<DisplayBlock?> displayBlock = Rx<DisplayBlock?>(null);

  /// The room name the server sent with a block, for a tablet that started blocked and so never
  /// received its display.
  String? _blockedRoomName;

  /// Tracks a calendar the server cannot read, and when that turns into "status unknown".
  final CalendarOutage calendarOutage = CalendarOutage();
  // ignore: unused_field
  DateTime? _lastSuccessfulFetchAt;

  @override
  void onInit() async {
    super.onInit();

    updateTime();
    
    // Check if display ID is set, redirect to display page if not
    final displayIdResult = AuthService.instance.getCurrentDisplayId();
    if (displayIdResult == null) {
      Get.offAll(() => const DisplayPage());
      return;
    } else {
      displayId.value = displayIdResult;
    }

    initializeTimers();
    await fetchDisplayData();

    loading.value = false;
  }

  void initializeTimers() {
    _pollingStopped = false;
    _scheduleNextFetch();

    _clock = Timer.periodic(const Duration(seconds: 1), (timer) => updateTime());
  }

  /// Schedules the next data refresh one delay ahead, rather than on a fixed period.
  ///
  /// Chaining the next timer only after the current fetch settles has a second benefit
  /// over Timer.periodic: a slow or hanging request can never stack up behind itself,
  /// so one tablet can never have several fetches in flight at once.
  void _scheduleNextFetch() {
    _dataTimer?.cancel();

    if (_pollingStopped) return;

    _dataTimer = Timer(_nextPollDelay(), () async {
      await fetchDisplayData();
      _scheduleNextFetch();
    });
  }

  Duration _nextPollDelay() {
    if (_consecutiveFailures == 0) {
      return Duration(
        seconds: _pollMinSeconds + _random.nextInt(_pollJitterSeconds + 1),
      );
    }

    // Double per failure (60s, 120s, 240s, ...) up to the cap. The delay is then drawn
    // from the whole [half, full] range instead of used as-is, so tablets that failed on
    // the same tick do not converge on an identical retry moment — and certainly not once
    // they all pile up against the cap.
    final int ceiling = min(
      60 * (1 << min(_consecutiveFailures - 1, 5)),
      _pollBackoffCapSeconds,
    );

    return Duration(seconds: ceiling ~/ 2 + _random.nextInt(ceiling ~/ 2 + 1));
  }

  void startAdvertisementTimers() {
    // Do not cancel _advertisementDismissTimer here — it may be actively
    // counting down while the ad is visible.

    final settings = globalSettings.value;
    if (settings?.advertisementEnabled != true) {
      showAdvertisement.value = false;
      _advertisementDismissTimer?.cancel();
      _advertisementIntervalTimer?.cancel();
      _advertisementIntervalTimer = null;
      _lastAdUrl = null;
      _lastAdInterval = null;
      return;
    }

    final adUrl = settings?.advertisementImageUrl;
    if (adUrl == null) {
      _advertisementIntervalTimer?.cancel();
      _advertisementIntervalTimer = null;
      _lastAdUrl = null;
      _lastAdInterval = null;
      return;
    }

    final intervalMinutes = settings?.advertisementInterval ?? 5;

    // Only recreate the timer when settings actually change to prevent
    // fetchDisplayData() (called every 60s) from resetting it before it fires.
    if (_advertisementIntervalTimer != null &&
        _lastAdUrl == adUrl &&
        _lastAdInterval == intervalMinutes) {
      return;
    }

    _advertisementIntervalTimer?.cancel();
    _lastAdUrl = adUrl;
    _lastAdInterval = intervalMinutes;

    _advertisementIntervalTimer = Timer.periodic(
      Duration(minutes: intervalMinutes),
      (timer) => _showAdvertisement(),
    );
  }

  void _showAdvertisement() {
    final settings = globalSettings.value;
    if (settings?.advertisementEnabled != true) return;

    final adUrl = settings?.advertisementImageUrl;
    if (adUrl == null) return;

    final durationSeconds = settings?.advertisementDuration ?? 15;

    showAdvertisement.value = true;
    _advertisementDismissTimer?.cancel();
    _advertisementDismissTimer = Timer(Duration(seconds: durationSeconds), () {
      showAdvertisement.value = false;
    });
  }

  void dismissAdvertisement() {
    showAdvertisement.value = false;
    _advertisementDismissTimer?.cancel();
  }

  void updateTime() {
    time.value = DateTime.now();
    syncLed();
  }

  // Whether the strips were driven since the last sync, so switching the setting off turns them
  // off once instead of leaving the last colour burning.
  bool _ledDriven = false;

  /// Keeps the LED strips (Philips SICP displays) in step with the room state.
  ///
  /// Runs on every clock tick; LedService only talks to the display when the colour changes.
  void syncLed() {
    // A paused display says nothing about the room, so the strips go off too.
    final enabled = (globalSettings.value?.ledEnabled ?? false) && displayBlock.value == null;

    if (!enabled) {
      if (_ledDriven) {
        _ledDriven = false;
        LedService.instance.apply(LedColor.off);
      }
      return;
    }

    _ledDriven = true;
    LedService.instance.apply(LedService.colorFor(
      reserved: isReserved,
      transitioning: isTransitioning,
      checkInActive: isCheckInActive,
    ));
  }

  String get roomName {
    return globalDisplay?.name ?? _blockedRoomName ?? 'meeting_room'.tr;
  }

  /// The line under the room name, e.g. "Floor 1, 12 seats". Empty when neither is set.
  String get roomSubline {
    final location = globalDisplay?.location?.trim();
    final capacity = globalDisplay?.capacity;
    return [
      if (location != null && location.isNotEmpty) location,
      if (capacity != null && capacity > 0)
        capacity == 1 ? 'one_seat'.tr : 'x_seats'.trParams({'count': capacity.toString()}),
    ].join(', ');
  }

  String get title {
    if (isReserved) {
      return currentEvent!.summary;
    }
    if (isCheckInActive) {
      return globalSettings.value?.textCheckin ?? 'check_in_now'.tr;
    }
    if (isTransitioning && !isReserved) {
      return globalSettings.value?.textTransitioning ?? 'to_be_reserved'.tr;
    }
    return globalSettings.value?.textAvailable ?? 'available'.tr;
  }

  /// Returns the start and end DateTime of the current event, or null if not reserved.
  Map<String, DateTime>? get meetingInfoTimes {
    if (!isReserved) {
      return null;
    }
    return {
      'start': currentEvent!.start,
      'end': currentEvent!.end,
    };
  }

  String get subtitle {
    if (isReserved && !isCheckInActive && currentEvent!.isAllDay) {
      final now = DateTime.now();
      final endOfToday = DateTime(now.year, now.month, now.day).add(const Duration(days: 1));

      // "23 hours 40 minutes left" is true but says nothing; what matters is that the room is
      // gone for the day, or for longer when the event spans several days.
      return currentEvent!.end.isAfter(endOfToday)
          ? 'until_date'.trParams({'date': DateFormat('E d MMM', Get.locale?.toString()).format(currentEvent!.end.subtract(const Duration(days: 1)))})
          : 'till_end_of_day'.tr;
    }

    if (isReserved && !isCheckInActive) {
      final currentEventEnd = currentEvent!.end;
      final totalMinutesLeft = currentEventEnd.difference(DateTime.now()).inMinutes;
      final hoursLeft = (totalMinutesLeft / 60).floor();
      final minutesLeft = (totalMinutesLeft - (hoursLeft * 60)).floor() + 1;

      return totalMinutesLeft < 60 ?
        'x_minutes_left'.trParams({'minutes': minutesLeft.toString()}) :
        'x_hours_x_minutes_left'.trParams({'hours': hoursLeft.toString(), 'minutes': minutesLeft.toString()});
    }

    if (isCheckInActive && currentEvent != null) {
      final totalMinutesLeft = currentEvent!.start.add(Duration(minutes: checkInGracePeriod)).difference(DateTime.now()).inMinutes;
      final hoursLeft = (totalMinutesLeft / 60).floor();
      final minutesLeft = (totalMinutesLeft - (hoursLeft * 60)).floor() + 1;

      return 'check_in_within_x_minutes'.trParams({'minutes': minutesLeft.toString()});
    }

    if (isCheckInActive && upcomingEvents.isNotEmpty) {
      final upcomingMeeting = upcomingEvents.first;
      final totalMinutesLeft = upcomingMeeting.start.difference(DateTime.now()).inMinutes;
      final hoursLeft = (totalMinutesLeft / 60).floor();
      final minutesLeft = (totalMinutesLeft - (hoursLeft * 60)).floor() + 1;

      return 'x_starts_in_x_minutes'.trParams({'meeting': upcomingMeeting.summary, 'minutes': minutesLeft.toString()});
    }

    if (upcomingEvents.isNotEmpty) {
      final upcomingStart = upcomingEvents.first.start;
      final totalMinutesLeft = upcomingStart.difference(DateTime.now()).inMinutes;
      final hoursLeft = (totalMinutesLeft / 60).floor();
      final minutesLeft = (totalMinutesLeft - (hoursLeft * 60)).floor() + 1;

      return totalMinutesLeft < 60 ?
        'for_x_minutes'.trParams({'minutes': minutesLeft.toString()}) :
        'for_x_hours_x_minutes'.trParams({'hours': hoursLeft.toString(), 'minutes': minutesLeft.toString()});
    }

    return 'till_end_of_day'.tr;
  }

  bool get isGlassTheme => globalSettings.value?.theme == 'glass';

  /// The state the display shows, as one value. Offline wins: a display that cannot reach the
  /// server may be showing a state that is no longer true.
  RoomTone get tone {
    if (isOffline.value || isServerUnreachable.value) return RoomTone.offline;
    if (isTransitioning || isCheckInActive) return RoomTone.transitioning;
    if (isReserved) return RoomTone.reserved;
    return RoomTone.available;
  }

  bool get isReserved {
    return currentEvent != null;
  }

  bool get isTransitioning {
    if (checkInEnabled) {
      return false;
    }

    if (isReserved) {
      final currentEventEnd = currentEvent!.end;
      final minutesLeft = currentEventEnd.difference(DateTime.now()).inMinutes;

      return minutesLeft < 10;
    }

    if (upcomingEvents.isNotEmpty) {
      final upcomingStart = upcomingEvents.first.start;
      final minutesLeft = upcomingStart.difference(DateTime.now()).inMinutes;

      return minutesLeft < 10;
    }

    return false;
  }

  // Returns true if there is an event with checkInRequired and we are within its check-in window (before/after start)
  bool get isCheckInActive {
    if (!checkInEnabled) {
      return false;
    }

    return checkInEvent != null;
  }

  EventModel? get checkInEvent {
    final now = DateTime.now();
    return events.firstWhereOrNull((e) {
      if (e.checkInRequired != true) return false;

      final start = e.start;
      final windowStart = start.subtract(Duration(minutes: checkInMinutes));
      final windowEnd = start.add(Duration(minutes: checkInGracePeriod));

      return now.isAfter(windowStart) && now.isBefore(windowEnd);
    });
  }

  EventModel? get currentEvent {
    DateTime now = DateTime.now();
    return events.where((e) => now.isAfter(e.start) && now.isBefore(e.end)).firstOrNull;
  }

  List<EventModel> get upcomingEvents {
    final DateTime now = DateTime.now();
    // Midnight tonight: anything from here on belongs to another day.
    final DateTime endOfToday = DateTime(now.year, now.month, now.day).add(const Duration(days: 1));

    // Only what is still to come *today*. Without the upper bound, a room with nothing left on the
    // agenda showed tomorrow's first meeting as "Next" with just a time, which reads as if it were
    // about to start. With it, the screen falls back to "No upcoming events" for the rest of the day.
    List<EventModel> nextEvents = events
        .where((e) => e.start.isAfter(now) && e.start.isBefore(endOfToday))
        .toList();

    nextEvents.sort((a, b) => a.start.compareTo(b.start));

    return nextEvents;
  }

  Future<bool> fetchDisplayData() async {
    try {
      DisplayDataModel displayData = await DisplayService.instance.getDisplayData(displayId.value);

      // Update global device, display, and settings
      if (AuthService.instance.currentDevice.value != null) {
        globalCurrentDevice = AuthService.instance.currentDevice.value;
        globalCurrentDevice!.display = displayData.display;
        globalDisplay = globalCurrentDevice!.display;
        globalSettings.value = globalDisplay?.settings;

        // Update reactive font family to trigger UI rebuild
        final newFontFamily = globalSettings.value?.fontFamily ?? 'Inter';
        if (currentFontFamily.value != newFontFamily) {
          currentFontFamily.value = newFontFamily;
        }

        // (Re-)start advertisement timers when settings are refreshed
        startAdvertisementTimers();

        AuthService.instance.currentDevice.refresh();
      }

      // Update events
      events.value = displayData.events
          .where((e) => e.status != EventStatus.cancelled)
          .map((e) {
            e.summary = getDisplayableSummary(e);
            return e;
          })
          .toList();

      isDataStale.value = false;
      isCalendarUnavailable.value = false;
      isOffline.value = false;
      isServerUnreachable.value = false;
      displayBlock.value = null;
      calendarOutage.succeeded();
      _lastSuccessfulFetchAt = DateTime.now();
      _consecutiveFailures = 0;
      return true;
    } catch (e) {
      if (DisplayBlock.isCalendarUnavailable(e)) {
        onCalendarUnavailable(e as ApiException, DateTime.now());
        return false;
      }

      final block = DisplayBlock.fromError(e);
      if (block != null) {
        onDisplayBlocked(block, e is ApiException ? e.displayName : null);
        return false;
      }

      isDataStale.value = true;
      isCalendarUnavailable.value = false;
      isOffline.value = _isNoInternetError(e);
      isServerUnreachable.value = !_isNoInternetError(e) && _isConnectivityError(e);
      _consecutiveFailures++;
      return false;
    }
  }

  /// The server answered that the display is paused. Not a failure: drop the old meetings, so
  /// nothing suggests the room is in use or free, and keep polling at the normal pace, so the
  /// display comes back within a minute or two of being resumed or upgraded.
  void onDisplayBlocked(DisplayBlock block, String? roomName) {
    _blockedRoomName = roomName;
    displayBlock.value = block;
    events.clear();
    // The meetings are gone, so a calendar failure after the resume has nothing to fall back on.
    calendarOutage.forget();
    isDataStale.value = false;
    isCalendarUnavailable.value = false;
    isOffline.value = false;
    isServerUnreachable.value = false;
    _consecutiveFailures = 0;
  }

  /// The server answered, but could not read the room's calendar. Within the grace period the last
  /// known meetings stay, marked as possibly outdated; after it, or with nothing read before, the
  /// screen says the status is unknown, so an empty day never reads as a free room. Polling stays
  /// at the normal pace, so the screen recovers within a minute or two of the calendar coming back.
  void onCalendarUnavailable(ApiException error, DateTime now) {
    _blockedRoomName = error.displayName ?? _blockedRoomName;
    _consecutiveFailures = 0;
    isOffline.value = false;
    isServerUnreachable.value = false;

    if (calendarOutage.failed(now)) {
      displayBlock.value = DisplayBlock.calendarUnavailable;
      events.clear();
      isDataStale.value = false;
      isCalendarUnavailable.value = false;
    } else {
      isDataStale.value = true;
      isCalendarUnavailable.value = true;
    }
  }

  void switchRoom() {
    _pollingStopped = true;
    _clock?.cancel();
    _dataTimer?.cancel();

    // Neutral on the room picker: the strips no longer say anything about a room.
    if (_ledDriven) {
      _ledDriven = false;
      LedService.instance.apply(LedColor.white);
    }

    Get.offAll(() => const DisplayPage());
  }

  // Manually refresh display data with cooldown to prevent spamming
  Future<void> refreshDisplayData() async {
    // Check if we're already refreshing
    if (isRefreshing.value) {
      return;
    }
    
    // Check cooldown period
    if (_lastRefreshTime != null) {
      final secondsSinceLastRefresh = DateTime.now().difference(_lastRefreshTime!).inSeconds;
      if (secondsSinceLastRefresh < _refreshCooldownSeconds) {
        return;
      }
    }
    
    isRefreshing.value = true;
    _lastRefreshTime = DateTime.now();

    final success = await fetchDisplayData();
    if (success) {
      Toast.showSuccess('display_data_refreshed'.tr);
    }
    isRefreshing.value = false;

    // Restart the cadence from now. Without this a tap during a backoff would refresh the
    // data but leave the long retry delay standing, so the next automatic poll could still
    // be minutes away even though the server is demonstrably reachable again.
    _scheduleNextFetch();
  }

  Future<void> bookRoom(int duration) async {
    if (isBooking.value) return; // Prevent multiple simultaneous bookings
    
    try {
      isBooking.value = true;
      bookingDuration.value = duration; // Track which button was clicked
      final summary = 'reserved'.tr;
      await DisplayService.instance.book(displayId.value, duration, summary: summary);
      await fetchDisplayData();
      Toast.showSuccess('room_booked'.tr);
      
      // Cancel the booking options timer since user took action
      _bookingOptionsTimer?.cancel();
      showBookingOptions.value = false;
    } catch (e) {
      if (e is ApiException && e.message != null) {
        Toast.showError(e.message!);
      } else if (_isConnectivityError(e)) {
        Toast.showError('no_internet_connection'.tr);
      } else {
        Toast.showError('could_not_book_room'.tr);
      }
    } finally {
      isBooking.value = false;
      bookingDuration.value = null; // Clear the tracked duration
    }
  }

  void showCustomBookingModal(BuildContext context, bool isPhone, double cornerRadius) {
    showDialog(
      context: context,
      barrierColor: isGlassTheme ? GlassTokens.scrim : null,
      // A dialog opens in a route of its own, outside the dashboard's scope, so it is handed the
      // theme again here.
      builder: (context) => GlassScope(
        enabled: isGlassTheme,
        child: CustomBookingModal(
          controller: this,
          isPhone: isPhone,
          cornerRadius: cornerRadius,
        ),
      ),
    );
  }

  Future<void> bookCustom(String title, DateTime startTime, DateTime endTime, {String? description, List<String>? attendees}) async {
    isBooking.value = true;
    try {
      await DisplayService.instance.bookCustom(displayId.value, title, startTime, endTime, description: description, attendees: attendees);
      await fetchDisplayData();
      Toast.showSuccess('room_booked'.tr);

      // Cancel the booking options timer since user took action
      _bookingOptionsTimer?.cancel();
      showBookingOptions.value = false;
    } catch (e) {
      if (e is ApiException && e.message != null) {
        Toast.showError(e.message!);
      } else if (_isConnectivityError(e)) {
        Toast.showError('no_internet_connection'.tr);
      } else {
        Toast.showError('could_not_book_room'.tr);
      }
    } finally {
      isBooking.value = false;
      bookingDuration.value = null; // Clear the tracked duration
    }
  }

  Future<List<EventModel>> getEventsForDate(DateTime date) async {
    return DisplayService.instance.getEventsForDate(displayId.value, date);
  }


  Future<void> cancelCurrentEvent() async {
    if (isCancelling.value) return; // Prevent multiple simultaneous cancellations
    
    try {
      isCancelling.value = true;
      if (currentEvent != null) {
        await DisplayService.instance.cancelEvent(displayId.value, currentEvent!.id);
        await fetchDisplayData();
        Toast.showSuccess('event_cancelled'.tr);
      }
    } catch (e) {
      if (e is ApiException && e.message != null) {
        Toast.showError(e.message!);
      } else if (_isConnectivityError(e)) {
        Toast.showError('no_internet_connection'.tr);
      } else {
        Toast.showError('could_not_cancel_event'.tr);
      }
    } finally {
      isCancelling.value = false;
    }
  }

  // Check if booking should be displayed based on display settings
  bool get bookingEnabled {
    return globalSettings.value?.bookingEnabled ?? false;
  }

  // Check if custom booking is available (server capability)
  bool get hasCustomBooking {
    return globalSettings.value?.hasCustomBooking ?? false;
  }

  // Check if current event can be cancelled based on cancel permission setting
  bool get canCancelCurrentEvent {
    // Early return: cannot cancel if there's no current event
    if (currentEvent == null) {
      return false;
    }
    
    final cancelPermission = globalSettings.value?.cancelPermission ?? 'all';
    
    if (cancelPermission == 'none') {
      return false;
    }
    
    if (cancelPermission == 'tablet_only') {
      // Only allow cancelling if the event was booked via tablet
      // currentEvent is guaranteed to be non-null at this point
      return currentEvent!.isTabletBooking;
    }
    
    // Default: 'all' - allow cancelling any event
    // currentEvent is guaranteed to be non-null at this point
    return true;
  }

  // Get border width based on border thickness setting
  double getBorderWidth() {
    final borderThickness = globalSettings.value?.borderThickness ?? 'medium';
    switch (borderThickness) {
      case 'small':
        return 1.33;
      case 'large':
        return 2.67;
      case 'medium':
      default:
        return 2.0;
    }
  }

  /// The factor for a text size step chosen in the dashboard. It multiplies the size the screen
  /// already scales to, so a step means the same thing on a phone as on a large panel.
  static double _fontScale(String? size) {
    switch (size) {
      case 'small':
        return 0.85;
      case 'large':
        return 1.25;
      case 'xlarge':
        return 1.5;
      case 'normal':
      default:
        return 1.0;
    }
  }

  double get roomNameScale => _fontScale(globalSettings.value?.fontSizeRoomName);

  double get clockScale => _fontScale(globalSettings.value?.fontSizeClock);

  /// The meeting title, or the state text when the room is free.
  double get titleScale => _fontScale(globalSettings.value?.fontSizeTitle);

  /// The time, organizer and time left under the title.
  double get detailsScale => _fontScale(globalSettings.value?.fontSizeDetails);

  /// The action buttons under the meeting details: book, check in, extend and end.
  double get buttonsScale => _fontScale(globalSettings.value?.fontSizeButtons);

  /// The bottom toolbar: the next meeting and the View schedule button.
  double get toolbarScale => _fontScale(globalSettings.value?.fontSizeToolbar);

  /// The calendar widget beside or in the main panel.
  double get calendarScale => _fontScale(globalSettings.value?.fontSizeCalendar);

  bool get extendEnabled {
    return globalSettings.value?.extendEnabled ?? false;
  }

  /// An all-day event already runs to midnight, so there is nothing to extend it by.
  bool get canExtendCurrentEvent {
    return extendEnabled && !(currentEvent?.isAllDay ?? false);
  }


  bool get showMeetingLocation {
    return globalSettings.value?.showMeetingLocation ?? false;
  }

  bool get showOrganizer {
    return globalSettings.value?.showOrganizer ?? false;
  }

  List<int> get availableExtendDurations {
    if (currentEvent == null) return [];
    final base = [15, 30, 60];
    if (upcomingEvents.isNotEmpty) {
      final minutesUntilNext = upcomingEvents.first.start.difference(currentEvent!.end).inMinutes;
      return base.where((min) => min <= minutesUntilNext).toList();
    }
    return base;
  }

  void toggleExtendOptions() {
    showExtendOptions.value = true;
    _extendOptionsTimer?.cancel();
    _extendOptionsTimer = Timer(const Duration(seconds: 30), () {
      showExtendOptions.value = false;
    });
  }

  void hideExtendOptions() {
    showExtendOptions.value = false;
    _extendOptionsTimer?.cancel();
  }

  Future<void> extendCurrentEvent(int minutes) async {
    if (isExtending.value || currentEvent == null) return;

    try {
      isExtending.value = true;
      extendDuration.value = minutes;
      final event = currentEvent!;
      final newEnd = event.end.add(Duration(minutes: minutes));
      await DisplayService.instance.extendEvent(displayId.value, event.id, newEnd);

      // Apply the new end time locally first so the display updates the moment the extend
      // succeeds, instead of only after the round-trip below.
      event.end = newEnd;
      events.refresh();

      Toast.showSuccess('event_extended'.tr);
      _extendOptionsTimer?.cancel();
      showExtendOptions.value = false;

      await fetchDisplayData();
    } catch (e) {
      if (e is ApiException && e.message != null) {
        Toast.showError(e.message!);
      } else if (_isConnectivityError(e)) {
        Toast.showError('no_internet_connection'.tr);
      } else {
        Toast.showError('could_not_extend_event'.tr);
      }
    } finally {
      isExtending.value = false;
      extendDuration.value = null;
    }
  }

  bool get calendarEnabled {
    return globalSettings.value?.calendarEnabled ?? false;
  }

  String get timelineWidgetMode {
    return globalSettings.value?.timelineWidgetMode ?? 'none';
  }

  bool get timelineWidgetEnabled {
    return timelineWidgetMode != 'none';
  }

  // Track if booking options are shown
  final RxBool showBookingOptions = RxBool(false);
  
  // Loading states for actions
  final RxBool isBooking = RxBool(false);
  final Rx<int?> bookingDuration = Rx<int?>(null); // Track which duration button was clicked
  final RxBool isCancelling = RxBool(false);
  final RxBool isExtending = RxBool(false);
  final Rx<int?> extendDuration = Rx<int?>(null);
  final RxBool showExtendOptions = RxBool(false);
  Timer? _extendOptionsTimer;
  
  // Timer for booking options timeout
  Timer? _bookingOptionsTimer;

  // Track if admin actions are temporarily visible
  final RxBool showAdminActionsTemporarily = RxBool(false);

  // Timer for admin actions timeout
  Timer? _adminActionsTimer;

  // Timer for long press detection (3 seconds)
  Timer? _longPressTimer;

  // Advertisement state
  final RxBool showAdvertisement = RxBool(false);
  Timer? _advertisementIntervalTimer;
  Timer? _advertisementDismissTimer;
  String? _lastAdUrl;
  int? _lastAdInterval;

  // Show booking options with 30-second timeout
  void toggleBookingOptions() {
    showBookingOptions.value = true;
    
    // Cancel any existing timer
    _bookingOptionsTimer?.cancel();
    
    // Set a 30-second timeout to automatically hide booking options
    _bookingOptionsTimer = Timer(const Duration(seconds: 30), () {
      showBookingOptions.value = false;
    });
  }

  // Hide booking options
  void hideBookingOptions() {
    showBookingOptions.value = false;
    _bookingOptionsTimer?.cancel();
  }
  // Start long press timer (3 seconds)
  void startLongPressTimer() {
    // Cancel any existing timer
    _longPressTimer?.cancel();
    
    // Set a 3-second timer to trigger reveal
    _longPressTimer = Timer(const Duration(seconds: 3), () {
      revealAdminActionsTemporarily();
    });
  }

  // Cancel long press timer
  void cancelLongPressTimer() {
    _longPressTimer?.cancel();
  }

  // Show admin actions temporarily (30 seconds)
  void revealAdminActionsTemporarily() {
    showAdminActionsTemporarily.value = true;
    
    // Show notification with duration
    Toast.showSuccess('admin_actions_enabled'.trParams({'seconds': '30'}));
    
    // Cancel any existing timer
    _adminActionsTimer?.cancel();
    
    // Set a 30-second timeout to automatically hide admin actions
    _adminActionsTimer = Timer(const Duration(seconds: 30), () {
      showAdminActionsTemporarily.value = false;
    });
  }

  int get checkInGracePeriod {
    return globalSettings.value?.checkInGracePeriod ?? 5;
  }

  bool get checkInEnabled {
    return globalSettings.value?.checkInEnabled ?? false;
  }

  int get checkInMinutes {
    return globalSettings.value?.checkInMinutes ?? 15;
  }

  void checkIn() async {
    try {
      await DisplayService.instance.checkInToEvent(displayId.value, checkInEvent!.id);
      await fetchDisplayData();
      Toast.showSuccess('checked_in'.tr);
    } catch (e) {
      Toast.showError('could_not_check_in'.tr);
    }
  }

  List<int> get availableBookingDurations {
    final base = [15, 30, 60];
    if (isCheckInActive) {
      return base.where((min) => min <= checkInGracePeriod).toList();
    }
    if (upcomingEvents.isNotEmpty) {
      final nextEvent = upcomingEvents.first;
      final minutesUntilNext = nextEvent.start.difference(DateTime.now()).inMinutes;
      return base.where((min) => min <= minutesUntilNext).toList();
    }
    return base;
  }

  /// Returns the summary to display for an event, respecting showMeetingTitle
  String getDisplayableSummary(EventModel event) {
    if (globalSettings.value?.showMeetingTitle == false) {
      return getReservedText();
    }
    return event.summary;
  }

  String getReservedText() {
    return globalSettings.value?.textReserved ?? 'reserved'.tr;
  }

  bool _isNoInternetError(dynamic e) {
    final s = e.toString().toLowerCase();
    return s.contains('network is unreachable') ||
        s.contains('no address associated');
  }

  bool _isConnectivityError(dynamic e) {
    final s = e.toString().toLowerCase();
    return e is SocketException ||
        e is TimeoutException ||
        s.contains('socketexception') ||
        s.contains('timeoutexception') ||
        s.contains('failed host lookup') ||
        s.contains('network is unreachable') ||
        s.contains('connection refused') ||
        s.contains('no address associated');
  }

  @override
  void dispose() {
    _pollingStopped = true;
    _clock?.cancel();
    _dataTimer?.cancel();
    _bookingOptionsTimer?.cancel();
    _adminActionsTimer?.cancel();
    _longPressTimer?.cancel();
    _advertisementIntervalTimer?.cancel();
    _advertisementDismissTimer?.cancel();
    _extendOptionsTimer?.cancel();

    super.dispose();
  }
}