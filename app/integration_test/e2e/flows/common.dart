import 'package:flutter_test/flutter_test.dart';
import 'package:get/get.dart';
import 'package:spacepad/components/event_line.dart';
import 'package:spacepad/date_format_helper.dart';

import '../support/app_driver.dart';
import '../support/fixture.dart';
import '../support/wait.dart';

/// Now, on the minute, so the times the tablet prints match the ones the test expects.
DateTime minute([Duration offset = Duration.zero]) {
  final t = DateTime.now().add(offset);
  return DateTime(t.year, t.month, t.day, t.hour, t.minute);
}

/// The time as the tablet prints it (24 or 12 hour, as the device is set).
String shown(WidgetTester tester, DateTime t) => formatTime(tester.element(statusTitle), t);

/// The upcoming-meeting line at the bottom of the dashboard contains [text].
Finder nextLineContains(String text) => find.descendant(of: find.byType(EventLine), matching: textContaining(text));

Finder get available => statusReads('available'.tr);

Future<void> waitAvailable(WidgetTester tester, String flow) => waitFor(tester, available, name: shot(flow));

/// Fails up front when something other than an E2E meeting holds the room now: flows that book or
/// show a meeting running now would fail for a reason that has nothing to do with the release.
Future<void> requireFreeRoom() async {
  final status = await fixture.roomStatus();
  if (status['busyNow'] == true) {
    throw StateError('The room is in use by a real meeting now or in the coming hour (${status['blocking']}); run again when it is free.');
  }
}

/// Whether the room's calendar keeps the subject of a meeting the test account makes. A Microsoft
/// 365 room mailbox replaces it with the organiser's name (the Exchange room settings
/// AddOrganizerToSubject and DeleteSubject), which is what the tablet and the portal then show.
/// That is Exchange behaviour, not Spacepad's, so for Outlook the test finds a meeting by its times.
bool get roomKeepsTitles => config.provider != 'outlook';

/// The meeting running now, as the dashboard shows it: by title, or by its time range.
Finder meetingNow(WidgetTester tester, String title, DateTime start, DateTime end) => roomKeepsTitles
    ? statusReads(title)
    : textContaining('${shown(tester, start)} - ${shown(tester, end)}');

/// The meeting in the upcoming line: by title, or by its start time.
Finder nextMeeting(WidgetTester tester, String title, DateTime start) =>
    nextLineContains(roomKeepsTitles ? title : shown(tester, start));

/// Whether a meeting from the room's view (provider list or portal schedule) is the one the test
/// made: by title, or by its start time.
bool isMeeting({required String title, required DateTime start, required String? shownTitle, required DateTime shownStart}) =>
    roomKeepsTitles ? shownTitle == title : shownStart.isAtSameMomentAs(start);

/// The same for a portal schedule entry.
bool isPortalMeeting(Map<String, dynamic> e, String title, DateTime start) =>
    isMeeting(title: title, start: start, shownTitle: e['title'] as String?, shownStart: DateTime.parse(e['start'] as String));

/// The same for an event from the room calendar.
bool isProviderMeeting(ProviderEvent e, String title, DateTime start) =>
    !e.allDay && isMeeting(title: title, start: start, shownTitle: e.title, shownStart: e.startTime);

/// A slot [earliest] from now for [length], with the room calendar empty from now to its end, so
/// the booking is the next meeting the tablet shows. The rooms are real and others book them too:
/// when a real meeting comes first, the flow is skipped rather than failed.
Future<DateTime> freeSlot(Duration earliest, Duration length) async {
  final start = minute(earliest), end = start.add(length), now = DateTime.now();
  final events = (await fixture.listProviderEvents()).where((e) => !e.allDay);
  if (events.any((e) => e.startTime.isBefore(end) && e.endTime.isAfter(now))) {
    throw FlowSkipped('a real meeting is booked in the room before ${start.hour}:${start.minute.toString().padLeft(2, '0')}');
  }
  return start;
}
