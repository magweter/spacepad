import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:spacepad/models/led_color.dart';
import 'package:spacepad/services/led/sicp_led_driver.dart';
import 'package:spacepad/services/led_service.dart';
import 'package:spacepad/services/sicp_service.dart';

/// Philips displays must keep working exactly as before Qbic support: the same driver choice and
/// byte for byte the same SICP frames on the wire.
void main() {
  test('Philips displays and unknown tablets get the SICP driver', () {
    for (final (manufacturer, brand, model) in [
      ('Philips', 'Philips', '10BDL4151T'),
      ('PHILIPS', 'philips', '10BDL4551T/00'),
      ('Philips', 'Philips', '10BDL3051T'),
      ('TPV', 'Philips', '24BDL4151T'),
      ('samsung', 'samsung', 'SM-T510'),
      ('', '', ''),
    ]) {
      expect(
          LedService.driverFor(
              manufacturer: manufacturer, brand: brand, model: model),
          isA<SicpLedDriver>(),
          reason: '$manufacturer $brand $model');
    }
  });

  test('the SICP driver keeps the Philips defaults', () {
    expect(SicpLedDriver.host, '127.0.0.1');
    expect(SicpLedDriver.defaultPort, 5000);
    expect(SicpLedDriver.monitorId, 1);
  });

  group('room states on a Philips display', () {
    late ServerSocket display;
    late List<String> frames;

    setUp(() async {
      frames = [];
      display = await ServerSocket.bind(InternetAddress.loopbackIPv4, 0);
      display.listen((socket) => socket.listen((data) {
            frames.add(SicpService.toHex(data));
            socket.add(SicpService.buildFrame(1, [0x00, 0x06])); // ACK
          }));
    });

    tearDown(() => display.close());

    test('send the same frames as before Qbic support', () async {
      var clock = DateTime(2026, 1, 1, 9);
      final service = LedService.withDriver(SicpLedDriver(port: display.port),
          now: () => clock);

      for (final color in [
        LedService.colorFor(
            reserved: false, transitioning: false, checkInActive: false),
        LedService.colorFor(
            reserved: false, transitioning: true, checkInActive: false),
        LedService.colorFor(
            reserved: true, transitioning: false, checkInActive: false),
        LedColor.white, // room picker
        LedColor.off, // paused or switched off
      ]) {
        await service.apply(color);
        clock = clock.add(const Duration(seconds: 1));
      }

      // Hard-coded on purpose: a change in framing or colours must fail here.
      expect(frames, [
        '09 01 00 F3 01 00 FF 00 05', // green
        '09 01 00 F3 01 FF 80 00 85', // orange
        '09 01 00 F3 01 FF 00 00 05', // red
        '09 01 00 F3 01 FF FF FF 05', // white
        '09 01 00 F3 00 00 00 00 FB', // off
      ]);
    });

    test('a password from the portal is ignored on a Philips display',
        () async {
      final service = LedService.withDriver(SicpLedDriver(port: display.port));
      await service.apply(LedColor.green, password: 'only-for-qbic');
      expect(frames, ['09 01 00 F3 01 00 FF 00 05']);
    });
  });
}
