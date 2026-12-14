import 'dart:async';

import 'package:flutter_test/flutter_test.dart';
import 'package:spacepad/models/led_color.dart';
import 'package:spacepad/services/led/led_driver.dart';
import 'package:spacepad/services/led_service.dart';

void main() {
  group('colorFor', () {
    test('a free room is green', () {
      expect(
          LedService.colorFor(
              reserved: false, transitioning: false, checkInActive: false),
          LedColor.green);
    });

    test('a reserved room is red', () {
      expect(
          LedService.colorFor(
              reserved: true, transitioning: false, checkInActive: false),
          LedColor.red);
    });

    test('a meeting about to start or end is orange, even while reserved', () {
      expect(
          LedService.colorFor(
              reserved: false, transitioning: true, checkInActive: false),
          LedColor.orange);
      expect(
          LedService.colorFor(
              reserved: true, transitioning: true, checkInActive: false),
          LedColor.orange);
    });

    test('waiting for a check-in is orange', () {
      expect(
          LedService.colorFor(
              reserved: false, transitioning: false, checkInActive: true),
          LedColor.orange);
    });
  });

  group('apply', () {
    late _FakeDriver driver;
    late DateTime clock;
    late LedService service;

    setUp(() {
      driver = _FakeDriver();
      clock = DateTime(2026, 1, 1, 9, 0);
      service = LedService.withDriver(driver, now: () => clock);
    });

    test('sends a colour once and not again while it is unchanged', () async {
      await service.apply(LedColor.green);
      await service.apply(LedColor.green);
      await service.apply(LedColor.green);
      expect(driver.sent, [LedColor.green]);
    });

    test('sends again when the colour changes', () async {
      await service.apply(LedColor.green);
      await service.apply(LedColor.red);
      await service.apply(LedColor.green);
      expect(driver.sent, [LedColor.green, LedColor.red, LedColor.green]);
    });

    test('a changed password bypasses both retry and re-assert delays',
        () async {
      driver.confirms = false;
      await service.apply(LedColor.green, password: 'old');
      driver.confirms = true;
      await service.apply(LedColor.green, password: 'panel-secret');
      await service.apply(LedColor.green, password: 'panel-secret');
      await service.apply(LedColor.green);
      expect(driver.passwords, ['old', 'panel-secret', null]);
    });

    for (final target in [LedColor.off, LedColor.white]) {
      test('sends only the latest ${target.label} request after a slow send',
          () async {
        final release = Completer<void>();
        driver.waitFor = release.future;
        final first = service.apply(LedColor.red, password: 'old');
        await pumpEventQueue();

        final skipped = service.apply(LedColor.green);
        final last = service.apply(target, password: 'new');
        await pumpEventQueue();
        expect(driver.sent, [LedColor.red]);

        release.complete();
        await Future.wait([first, skipped, last]);
        expect(driver.sent, [LedColor.red, target]);
        expect(driver.passwords, ['old', 'new']);
      });
    }

    test('re-asserts an unchanged colour after a while', () async {
      await service.apply(LedColor.green);
      clock = clock.add(LedService.reassertAfter - const Duration(seconds: 1));
      await service.apply(LedColor.green);
      expect(driver.sent, hasLength(1));

      clock = clock.add(const Duration(seconds: 2));
      await service.apply(LedColor.green);
      expect(driver.sent, hasLength(2));
    });

    test('retries a failed send sooner, but not every second', () async {
      driver.confirms = false;
      await service.apply(LedColor.green);
      clock = clock.add(const Duration(seconds: 5));
      await service.apply(LedColor.green);
      expect(driver.sent, hasLength(1));

      clock = clock.add(LedService.retryAfter);
      await service.apply(LedColor.green);
      expect(driver.sent, hasLength(2));
    });

    test('a driver that throws counts as a failed send', () async {
      driver.error = StateError('boom');
      await service.apply(LedColor.green);
      clock = clock.add(const Duration(seconds: 5));
      await service.apply(LedColor.green);
      expect(driver.sent, hasLength(1));

      clock = clock.add(LedService.retryAfter);
      await service.apply(LedColor.green);
      expect(driver.sent, hasLength(2));
    });
  });
}

class _FakeDriver implements LedDriver {
  final List<LedColor> sent = [];
  final List<String?> passwords = [];
  bool confirms = true;
  Object? error;
  Future<void>? waitFor;

  @override
  Future<bool> show(LedColor color, {String? password}) async {
    sent.add(color);
    passwords.add(password);
    if (waitFor != null) await waitFor;
    if (error != null) throw error!;
    return confirms;
  }
}
