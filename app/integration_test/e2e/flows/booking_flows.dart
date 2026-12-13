import 'package:flutter_test/flutter_test.dart';
import 'package:get/get.dart';
import 'package:spacepad/components/action_button.dart';

import '../support/app_driver.dart';
import '../support/fixture.dart';
import '../support/wait.dart';
import 'common.dart';

/// Flows 5 to 7: booking from the portal and from the tablet, and acting on a meeting at the door.
Future<void> bookingFlows(FlowRun run, WidgetTester tester) async {
  ProviderEvent? booked;

  await run.flow('5', () async {
    final t = config.title('5');
    // After the bookings of flows 6 and 7 (now, up to 30 minutes), and removed again at the end.
    final start = await freeSlot(const Duration(minutes: 45), const Duration(minutes: 30));
    try {
      final result = await fixture.portalBook(t, start, start.add(const Duration(minutes: 30)));
      expect(result.status, 200, reason: 'the portal booked the room: ${result.body}');

      await eventually(tester, () async => (await fixture.listProviderEvents()).any((e) => isProviderMeeting(e, t, start)),
          name: shot('5-provider'), what: '$t in the room calendar');
      await waitFor(tester, nextMeeting(tester, t, start), name: shot('5-tablet'));
    } finally {
      await fixture.deleteProviderEventsTitled(t);
    }
  });

  await run.flow('6', () async {
    await requireFreeRoom();
    await waitAvailable(tester, '6-free');
    final before = DateTime.now();

    await tapSettled(tester, actionButton('book_now'));
    await tester.pumpAndSettle();
    await tapSettled(tester, actionButton('15 min'));
    await waitForGone(tester, available, name: shot('6-tablet'));

    await eventually(tester, () async {
      final events = await fixture.listProviderEvents();
      booked = events.where((e) => !e.allDay && e.startTime.difference(before).inMinutes.abs() <= 2 && e.endTime.difference(e.startTime).inMinutes == 15).firstOrNull;
      return booked != null;
    }, name: shot('6-provider'), what: 'a 15 minute booking from now in the room calendar');

    // By time: an Outlook room may rename the booking to its organiser at any moment.
    await eventually(tester, () async => (await fixture.portalSchedule()).any((e) => e['tablet'] == true && DateTime.parse(e['start'] as String).isAtSameMomentAs(booked!.startTime)),
        name: shot('6-portal'), what: 'the tablet booking in the portal schedule');
  });

  await run.flow('7', () async {
    await tapSettled(tester, actionButton('extend'));
    await tester.pumpAndSettle();
    await tapSettled(tester, actionButton('+15 min'));
    await eventually(tester, () async {
      final now = (await fixture.listProviderEvents()).where((e) => !e.allDay && e.startTime.isAtSameMomentAs(booked!.startTime)).firstOrNull;
      return now != null && now.endTime.difference(now.startTime).inMinutes == 30;
    }, name: shot('7-extend'), what: 'the booking extended to 30 minutes in the room calendar');

    await tapSettled(tester, actionButton('end_now'));
    await tester.pumpAndSettle();
    await waitAvailable(tester, '7-ended');
    await eventually(tester, () async => !(await fixture.listProviderEvents()).any((e) => !e.allDay && e.startTime.isAtSameMomentAs(booked!.startTime)),
        name: shot('7-cancelled'), what: 'the booking gone from the room calendar');
  }, needs: ['6']);

  await run.flow('7-checkin', () async {
    final t = config.title('7c');
    final start = minute(const Duration(minutes: 2));
    try {
      await fixture.setSettings(checkIn: true);
      await fixture.createProviderEvent(t, start, minute(const Duration(minutes: 22)));

      await waitFor(tester, actionButton('check_in'), name: shot('7c-button'));
      await tapSettled(tester, actionButton('check_in'));
      await waitFor(tester, find.text('checked_in'.tr), name: shot('7c-toast'));
      await eventually(tester, () async => (await fixture.portalSchedule()).any((e) => isPortalMeeting(e, t, start) && e['checkedIn'] == true),
          name: shot('7c-portal'), what: 'the meeting checked in, in the portal schedule');
    } finally {
      await fixture.deleteProviderEventsTitled(t);
      await fixture.setSettings(checkIn: false);
    }
  });
}

/// Whether the dashboard button for [key] is shown but disabled.
bool isDisabled(String key) => (actionButton(key).evaluate().single.widget as ActionButton).disabled;
