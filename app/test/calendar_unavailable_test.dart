import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:get/get.dart';
import 'package:google_fonts/google_fonts.dart';
import 'package:http/http.dart' as http;
import 'package:spacepad/components/action_panel.dart';
import 'package:spacepad/components/meeting_meta_row.dart';
import 'package:spacepad/components/status_title.dart';
import 'package:spacepad/controllers/dashboard_controller.dart';
import 'package:spacepad/exceptions/api_exception.dart';
import 'package:spacepad/models/calendar_outage.dart';
import 'package:spacepad/models/display_block.dart';
import 'package:spacepad/models/display_model.dart';
import 'package:spacepad/models/display_settings_model.dart';
import 'package:spacepad/models/event_model.dart';
import 'package:spacepad/models/event_status.dart';
import 'package:spacepad/pages/dashboard_page.dart';
import 'package:spacepad/translations/translations.dart';

ApiException _from(int status, String body) => ApiException.fromResponse(http.Response(body, status));

final _unavailable = _from(503, '{"message":"x","error_code":"calendar_unavailable","display":{"name":"Horizon S"}}');

DisplaySettingsModel _settings(String theme) => DisplaySettingsModel(
      checkInEnabled: false,
      bookingEnabled: true,
      hasCustomBooking: false,
      checkInGracePeriod: 5,
      checkInMinutes: 15,
      calendarEnabled: true,
      hideAdminActions: false,
      showMeetingTitle: true,
      theme: theme,
      fontFamily: 'Inter',
      extendEnabled: true,
      showOrganizer: true,
      timelineWidgetEnabled: false,
      timelineWidgetMode: 'none',
      fontSizeRoomName: 'normal',
      fontSizeClock: 'normal',
      fontSizeTitle: 'normal',
      fontSizeDetails: 'normal',
      fontSizeToolbar: 'normal',
      fontSizeCalendar: 'normal',
    );

EventModel _meetingNow() {
  final now = DateTime.now();
  return EventModel(
    id: 'current',
    status: EventStatus.confirmed,
    summary: 'Planning',
    start: now.subtract(const Duration(minutes: 10)),
    end: now.add(const Duration(minutes: 50)),
  );
}

/// The dashboard without its services: no API, no timers.
class _FakeDashboardController extends DashboardController {
  final DisplaySettingsModel settings;

  _FakeDashboardController(this.settings);

  @override
  void onInit() {
    updateTime();
    globalDisplay = DisplayModel(id: '1', name: 'Horizon S', location: '', capacity: 6, settings: settings);
    globalSettings.value = settings;
    loading.value = false;
  }
}

void main() {
  setUpAll(() => GoogleFonts.config.allowRuntimeFetching = false);

  group('the server answer', () {
    test('calendar_unavailable is recognised, with the room name', () {
      expect(DisplayBlock.isCalendarUnavailable(_unavailable), isTrue);
      expect(_unavailable.displayName, 'Horizon S');
    });

    test('it is not a pause, and other errors are not it', () {
      expect(DisplayBlock.fromError(_unavailable), isNull);
      expect(DisplayBlock.isCalendarUnavailable(_from(500, '<html>oops</html>')), isFalse);
      expect(DisplayBlock.isCalendarUnavailable(_from(400, '{"error_code":"display_paused"}')), isFalse);
      expect(DisplayBlock.isCalendarUnavailable(Exception('socket')), isFalse);
    });
  });

  group('the grace period', () {
    final start = DateTime(2026, 12, 5, 10);

    test('after a good read, the last known meetings stay for a few minutes', () {
      final outage = CalendarOutage()..succeeded();

      expect(outage.failed(start), isFalse);
      expect(outage.failed(start.add(const Duration(minutes: 2))), isFalse);
      expect(outage.failed(start.add(CalendarOutage.grace)), isTrue);
    });

    test('without a good read there is nothing to fall back on, so it shows at once', () {
      expect(CalendarOutage().failed(start), isTrue);
    });

    test('after a pause there are no meetings to fall back on, so it shows at once', () {
      final outage = CalendarOutage()..succeeded();
      outage.failed(start);
      outage.forget();

      expect(outage.failed(start.add(const Duration(seconds: 1))), isTrue);
    });

    test('a good read in between starts the wait again', () {
      final outage = CalendarOutage()..succeeded();
      outage.failed(start);
      outage.succeeded();

      expect(outage.failed(start.add(CalendarOutage.grace)), isFalse);
    });
  });

  group('the controller', () {
    tearDown(Get.reset);

    test('within the grace period: last known meetings, marked as possibly outdated', () {
      final controller = Get.put<DashboardController>(_FakeDashboardController(_settings('classic')));
      controller.events.assignAll([_meetingNow()]);
      controller.calendarOutage.succeeded();

      controller.onCalendarUnavailable(_unavailable, DateTime.now());

      expect(controller.displayBlock.value, isNull);
      expect(controller.events, hasLength(1));
      expect(controller.isDataStale.value, isTrue);
    });

    test('a paused display resumed while its calendar is broken says unknown at once, not paused', () {
      final controller = Get.put<DashboardController>(_FakeDashboardController(_settings('classic')));
      controller.calendarOutage.succeeded();
      controller.onDisplayBlocked(DisplayBlock.paused, null);

      controller.onCalendarUnavailable(_unavailable, DateTime.now());

      expect(controller.displayBlock.value, DisplayBlock.calendarUnavailable);
    });

    test('after the grace period: status unknown, and no meetings left to suggest otherwise', () {
      final controller = Get.put<DashboardController>(_FakeDashboardController(_settings('classic')));
      controller.events.assignAll([_meetingNow()]);
      controller.calendarOutage.succeeded();

      controller.onCalendarUnavailable(_unavailable, DateTime.now());
      controller.onCalendarUnavailable(_unavailable, DateTime.now().add(CalendarOutage.grace));

      expect(controller.displayBlock.value, DisplayBlock.calendarUnavailable);
      expect(controller.events, isEmpty);
      expect(controller.isDataStale.value, isFalse);
    });
  });

  for (final theme in ['classic', 'glass']) {
    for (final screen in const [Size(1024, 600), Size(1180, 820)]) {
      testWidgets('the status unknown screen ($theme, ${screen.width.toInt()}x${screen.height.toInt()})', (tester) async {
        tester.view.physicalSize = screen;
        tester.view.devicePixelRatio = 1;
        addTearDown(tester.view.reset);
        addTearDown(Get.reset);

        final controller = Get.put<DashboardController>(_FakeDashboardController(_settings(theme)));
        controller.displayBlock.value = DisplayBlock.calendarUnavailable;

        await tester.pumpWidget(GetMaterialApp(
          translations: AppTranslations(),
          locale: const Locale('nl'),
          home: const DashboardPage(),
        ));
        await tester.pump();

        expect(tester.takeException(), isNull, reason: 'the layout overflowed');
        expect(find.text('Status onbekend'), findsOneWidget);
        expect(find.text('Dit scherm is gepauzeerd'), findsNothing);
        expect(find.text('Horizon S'), findsOneWidget);
        // Nothing that reads as free or in use, and no booking.
        expect(find.byType(StatusTitle), findsNothing);
        expect(find.byType(ActionPanel), findsNothing);
      });
    }
  }

  /// The title size, the size of the line under it and the gap between the two, on the normal
  /// screen of a free room ([block] null) or on a paused or status unknown screen.
  Future<({double title, double sub, double gap})> measure(WidgetTester tester, String theme, DisplayBlock? block) async {
    tester.view.physicalSize = const Size(1180, 820);
    tester.view.devicePixelRatio = 1;
    await tester.pumpWidget(const SizedBox());
    Get.reset();
    final controller = Get.put<DashboardController>(_FakeDashboardController(_settings(theme)));
    controller.displayBlock.value = block;
    await tester.pumpWidget(GetMaterialApp(
      translations: AppTranslations(),
      locale: const Locale('nl'),
      home: const DashboardPage(),
    ));
    await tester.pump();
    final title = block == null
        ? find.descendant(of: find.byType(StatusTitle), matching: find.byType(Text)).first
        : find.byKey(const ValueKey('display-blocked-title'));
    final sub = block == null
        ? find.descendant(of: find.byType(MeetingMetaRow), matching: find.text(controller.subtitle)).first
        : find.byKey(const ValueKey('display-blocked-body'));
    return (
      title: tester.widget<Text>(title).style!.fontSize!,
      sub: tester.widget<Text>(sub).style!.fontSize!,
      gap: tester.getTopLeft(sub).dy - tester.getBottomLeft(title).dy,
    );
  }

  for (final theme in ['classic', 'glass']) {
    for (final block in DisplayBlock.values) {
      testWidgets('the ${block.name} screen is set like the room status ($theme)', (tester) async {
        addTearDown(tester.view.reset);
        addTearDown(Get.reset);

        final normal = await measure(tester, theme, null);
        final blocked = await measure(tester, theme, block);
        expect(blocked.title, normal.title);
        expect(blocked.sub, normal.sub);
        expect(blocked.gap, normal.gap);
      });
    }
  }

  testWidgets('classic leaves a little room between the title and the line under it', (tester) async {
    addTearDown(tester.view.reset);
    addTearDown(Get.reset);

    // 1180x820: the dashboard scale is 820 / 750, so 10 points come out as 11.
    final normal = await measure(tester, 'classic', null);
    expect(normal.gap, greaterThanOrEqualTo(11));
  });

  testWidgets('classic sets the status title at 48 points on the dashboard scale', (tester) async {
    addTearDown(tester.view.reset);
    addTearDown(Get.reset);

    // 1180x820: the dashboard scale is 820 / 750.
    final normal = await measure(tester, 'classic', null);
    expect(normal.title, closeTo(48 * 820 / 750, 0.6));
  });

  testWidgets('glass sets a title of two lines close together and keeps room under it', (tester) async {
    addTearDown(tester.view.reset);
    addTearDown(Get.reset);

    final normal = await measure(tester, 'glass', null);
    final title = tester.widget<Text>(
      find.descendant(of: find.byType(StatusTitle), matching: find.byType(Text)).first,
    );
    expect(title.style!.height, lessThanOrEqualTo(1.05));
    expect(normal.gap, greaterThanOrEqualTo(11));
  });

  testWidgets('the stale label says the sync is interrupted', (tester) async {
    tester.view.physicalSize = const Size(1180, 820);
    tester.view.devicePixelRatio = 1;
    addTearDown(tester.view.reset);
    addTearDown(Get.reset);

    final controller = Get.put<DashboardController>(_FakeDashboardController(_settings('classic')));
    controller.isDataStale.value = true;
    await tester.pumpWidget(GetMaterialApp(
      translations: AppTranslations(),
      locale: const Locale('nl'),
      home: const DashboardPage(),
    ));
    await tester.pump();

    expect(find.text('Synchronisatie onderbroken'), findsOneWidget);
  });

  testWidgets('the label says the calendar is unavailable while the server cannot read it', (tester) async {
    tester.view.physicalSize = const Size(1180, 820);
    tester.view.devicePixelRatio = 1;
    addTearDown(tester.view.reset);
    addTearDown(Get.reset);

    final controller = Get.put<DashboardController>(_FakeDashboardController(_settings('classic')));
    controller.events.assignAll([_meetingNow()]);
    controller.calendarOutage.succeeded();
    controller.onCalendarUnavailable(_unavailable, DateTime.now());
    await tester.pumpWidget(GetMaterialApp(
      translations: AppTranslations(),
      locale: const Locale('nl'),
      home: const DashboardPage(),
    ));
    await tester.pump();

    expect(find.text('Kalender onbeschikbaar'), findsOneWidget);
    expect(find.text('Synchronisatie onderbroken'), findsNothing);

    // Any other failure afterwards is a sync problem again, not a calendar one.
    controller.isCalendarUnavailable.value = false;
    await tester.pump();
    expect(find.text('Synchronisatie onderbroken'), findsOneWidget);
  });

  test('a successful read clears the calendar label', () {
    addTearDown(Get.reset);
    final controller = Get.put<DashboardController>(_FakeDashboardController(_settings('classic')));
    controller.events.assignAll([_meetingNow()]);
    controller.calendarOutage.succeeded();
    controller.onCalendarUnavailable(_unavailable, DateTime.now());
    expect(controller.isCalendarUnavailable.value, isTrue);

    controller.onDisplayBlocked(DisplayBlock.paused, null);
    expect(controller.isCalendarUnavailable.value, isFalse);
  });
}
