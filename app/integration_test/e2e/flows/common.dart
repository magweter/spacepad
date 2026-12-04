import 'package:flutter_test/flutter_test.dart';
import 'package:get/get.dart';
import 'package:spacepad/components/event_line.dart';
import 'package:spacepad/date_format_helper.dart';

import '../support/app_driver.dart';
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
  if (await fixture.roomBusyNow()) {
    throw StateError('The room is in use by a real meeting right now; run again when it is free.');
  }
}
