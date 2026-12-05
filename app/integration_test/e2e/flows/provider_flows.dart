import 'package:flutter_test/flutter_test.dart';
import 'package:spacepad/components/glass_theme.dart';

import '../support/app_driver.dart';
import '../support/wait.dart';
import 'common.dart';

/// Flows 1 to 4: meetings made in Google or Outlook itself, as a colleague would.
Future<void> providerFlows(FlowRun run, WidgetTester tester) async {
  String? id;
  late DateTime start1, end1, start2;

  await run.flow('1', () async {
    await requireFreeRoom();
    final t = config.title('1');
    final start = start1 = minute(const Duration(minutes: -5));
    final end = end1 = minute(const Duration(minutes: 25));
    id = await fixture.createProviderEvent(t, start, end);

    await waitFor(tester, statusTitle, name: shot('1-dashboard'));
    await waitFor(tester, meetingNow(tester, t, start, end), name: shot('1'));
    // Local time, not the server's UTC hour.
    expect(textContaining(shown(tester, start)), findsWidgets, reason: 'start time ${shown(tester, start)} on screen');
    expect(textContaining(shown(tester, end)), findsWidgets, reason: 'end time ${shown(tester, end)} on screen');

    final listed = (await fixture.portalSchedule()).where((e) => isPortalMeeting(e, t, start)).toList();
    expect(listed, hasLength(1), reason: 'the portal schedule lists the meeting');
    final organizer = listed.first['organizer'] as String?;
    expect(organizer, isNotNull, reason: 'the meeting carries its organiser');
    await waitFor(tester, textContaining(organizer!), name: shot('1-organizer'));
  });

  await run.flow('2', () async {
    final t = config.title('2');
    final start = start2 = minute(const Duration(minutes: 60));
    await fixture.updateProviderEvent(id!, title: t, start: start, end: minute(const Duration(minutes: 90)));

    await waitForGone(tester, meetingNow(tester, config.title('1'), start1, end1), name: shot('2'));
    await waitAvailable(tester, '2');
    await waitFor(tester, nextMeeting(tester, t, start), name: shot('2-next'));
    expect(nextLineContains(shown(tester, start)), findsWidgets, reason: 'the new start time in the next-meeting line');
  }, needs: ['1']);

  await run.flow('3', () async {
    await fixture.deleteProviderEvent(id!);
    await waitForGone(tester, nextMeeting(tester, config.title('2'), start2), name: shot('3'));
    await waitAvailable(tester, '3');
  }, needs: ['2']);

  // Also when flow 2 or 3 failed: a leftover would be the next meeting in flow 5 and hold the
  // room for the flows that need it free.
  if (id != null) await fixture.deleteProviderEvent(id!).catchError((_) {});

  await run.flow('4', () async {
    final t = config.title('4');
    final today = minute();
    final midnight = DateTime(today.year, today.month, today.day);
    try {
      await fixture.createProviderEvent(t, midnight, midnight.add(const Duration(days: 1)), allDay: true);
      if (!roomKeepsTitles) {
        // An Exchange room declines an all-day invitation when that day holds any other booking.
        try {
          await eventually(tester, () async => (await fixture.listProviderEvents()).any((e) => e.allDay),
              name: shot('4-accepted'), what: 'the all-day meeting in the room calendar', timeout: const Duration(seconds: 45));
        } on TestFailure {
          throw FlowSkipped('the room declined the all-day meeting (Exchange does when the day has another booking)');
        }
      }

      await fixture.setSettings(allDayBlocking: true);
      // An all-day meeting has no time range to find it by; for Outlook, the room no longer free is the check.
      if (roomKeepsTitles) {
        await waitFor(tester, statusReads(t), name: shot('4-blocking'));
      } else {
        await waitForGone(tester, available, name: shot('4-blocking'));
      }

      await fixture.setSettings(allDayBlocking: false);
      await waitAvailable(tester, '4-not-blocking');
    } finally {
      await fixture.deleteProviderEventsTitled(t);
    }
  });

  await run.flow('8', () async {
    await fixture.setSettings(booking: false);
    await waitForGone(tester, actionButton('book_now'), name: shot('8-booking-off'));
    await fixture.setSettings(booking: true);
    await waitFor(tester, actionButton('book_now'), name: shot('8-booking-on'));

    await fixture.setSettings(theme: 'glass');
    await waitFor(tester, find.byType(GlassGlow), name: shot('8-glass'));
    await fixture.setSettings(theme: 'classic');
    await waitForGone(tester, find.byType(GlassGlow), name: shot('8-classic'));
  });
}
