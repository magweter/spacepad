import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:get/get.dart';
import 'package:spacepad/models/calendar_outage.dart';

import '../support/app_driver.dart';
import '../support/wait.dart';
import 'booking_flows.dart' show isDisabled;
import 'common.dart';

final _stale = find.byKey(const ValueKey('stale-banner'));

/// F1 to F4. F2 runs last: it takes the shared stage down for about a minute.
Future<void> failureFlows(FlowRun run, WidgetTester tester) async {
  await run.flow('F3', () async {
    final t = config.title('F3');
    final start = minute(const Duration(minutes: 10));
    try {
      await requireFreeRoom();
      await fixture.createProviderEvent(t, start, start.add(const Duration(minutes: 30)));
      await waitFor(tester, nextMeeting(tester, t, start), name: shot('F3-shown'));

      // The tablet offers no booking that runs into the meeting.
      await tapSettled(tester, actionButton('book_now'));
      await tester.pumpAndSettle();
      expect(isDisabled('15 min'), isTrue, reason: '15 minutes would run into the meeting at +10');
      expect(isDisabled('30 min'), isTrue);
      await tapSettled(tester, actionButton('cancel'));
      await tester.pumpAndSettle();

      // The portal refuses the slot.
      final result = await fixture.portalBook(config.title('F3b'), start, start.add(const Duration(minutes: 30)));
      expect(result.status, 422, reason: 'the portal refuses a taken slot: ${result.body}');
      // Counted by start time: on Outlook the room shows the organiser, not the title.
      expect((await fixture.listProviderEvents()).where((e) => !e.allDay && e.startTime.isAtSameMomentAs(start)), hasLength(1),
          reason: 'no double meeting in the room');
    } finally {
      await fixture.deleteProviderEventsTitled(t);
      await fixture.deleteProviderEventsTitled(config.title('F3b'));
    }
  });

  await run.flow('F4', () async {
    try {
      await fixture.pause();
      await waitFor(tester, find.text('display_paused_title'.tr), name: shot('F4-paused'));
    } finally {
      await fixture.unpause();
    }
    await waitFor(tester, statusTitle, name: shot('F4-back'));
  });

  await run.flow('F1', () async {
    final t = config.title('F1');
    final start = minute(const Duration(minutes: -5)), end = minute(const Duration(minutes: 25));
    // The outer finally removes the meeting also when a check fails: a leftover would hold the room for F2.
    // Built while the dashboard is up: on Outlook the finder needs the status title to know the
    // time format, and the status unknown screen has none.
    late final Finder meeting;
    try {
      try {
        await requireFreeRoom();
        await fixture.createProviderEvent(t, start, end);
        meeting = meetingNow(tester, t, start, end);
        await waitFor(tester, meeting, name: shot('F1-shown'));

        await fixture.breakToken();
        await eventually(tester, () async => await fixture.accountStatus() == 'error',
            name: shot('F1-account'), what: 'the account marked as needing a reconnect');
        // First the last known meetings, marked as possibly outdated: never a free room.
        await waitFor(tester, _stale, name: shot('F1-stale'));
        expect(meeting, findsWidgets, reason: 'the last known meeting stays during the grace period');
        expect(statusReads('available'.tr), findsNothing,
            reason: 'with a broken calendar account the tablet must not call an occupied room free');
        // After the grace period the tablet says it does not know, rather than guess.
        await waitFor(tester, find.text('calendar_unavailable_title'.tr),
            name: shot('F1-unknown'), timeout: CalendarOutage.grace + const Duration(minutes: 2));
        expect(statusReads('available'.tr), findsNothing, reason: 'the unknown screen does not call the room free');
      } finally {
        await fixture.restoreToken();
      }
      await waitFor(tester, meeting, name: shot('F1-restored'));
    } finally {
      await fixture.deleteProviderEventsTitled(t);
    }
  });

  await run.flow('F2', () async {
    final t = config.title('F2');
    final start = minute(const Duration(minutes: -5)), end = minute(const Duration(minutes: 25));
    try {
      await requireFreeRoom();
      await fixture.createProviderEvent(t, start, end);
      await waitFor(tester, meetingNow(tester, t, start, end), name: shot('F2-shown'));

      await fixture.maintenance(true);
      await waitFor(tester, _stale, name: shot('F2-stale'));
      expect(meetingNow(tester, t, start, end), findsWidgets, reason: 'the last known meeting stays on screen');
    } finally {
      await fixture.maintenance(false);
    }
    await waitForGone(tester, _stale, name: shot('F2-recovered'));
    await fixture.deleteProviderEventsTitled(t);
  });
}
