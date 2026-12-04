import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:get/get.dart';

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
      await waitFor(tester, nextLineContains(t), name: shot('F3-shown'));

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
      expect((await fixture.providerEventsTitled(config.title('F3b'))), isEmpty, reason: 'no double meeting in the room');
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
    // The outer finally removes the meeting also when a check fails: a leftover would hold the room for F2.
    try {
      try {
        await requireFreeRoom();
        await fixture.createProviderEvent(t, minute(const Duration(minutes: -5)), minute(const Duration(minutes: 25)));
        await waitFor(tester, statusReads(t), name: shot('F1-shown'));

        await fixture.breakToken();
        await eventually(tester, () async => await fixture.accountStatus() == 'error',
            name: shot('F1-account'), what: 'the account marked as needing a reconnect');
        // Give the tablet two polls on the broken account, then look.
        await tester.pump(const Duration(seconds: 15));
        expect(statusTitle.evaluate().isNotEmpty || _stale.evaluate().isNotEmpty, isTrue, reason: 'the tablet still shows its dashboard');
        // ignore: avoid_print
        print('E2E-OBSERVED F1 ${config.provider} broken account, tablet shows: ${visibleTexts().join(' / ')}');
        expect(statusReads('available'.tr), findsNothing,
            reason: 'with a broken calendar account the tablet must not call an occupied room free');
      } finally {
        await fixture.restoreToken();
      }
      await waitFor(tester, statusReads(t), name: shot('F1-restored'));
    } finally {
      await fixture.deleteProviderEventsTitled(t);
    }
  });

  await run.flow('F2', () async {
    final t = config.title('F2');
    try {
      await requireFreeRoom();
      await fixture.createProviderEvent(t, minute(const Duration(minutes: -5)), minute(const Duration(minutes: 25)));
      await waitFor(tester, statusReads(t), name: shot('F2-shown'));

      await fixture.maintenance(true);
      await waitFor(tester, _stale, name: shot('F2-stale'));
      expect(statusReads(t), findsOneWidget, reason: 'the last known meeting stays on screen');
    } finally {
      await fixture.maintenance(false);
    }
    await waitForGone(tester, _stale, name: shot('F2-recovered'));
    await fixture.deleteProviderEventsTitled(t);
  });
}
