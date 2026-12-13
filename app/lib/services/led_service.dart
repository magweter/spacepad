import 'dart:async';
import 'dart:io';

import 'package:device_info_plus/device_info_plus.dart';
import 'package:spacepad/models/led_color.dart';
import 'package:spacepad/services/led/led_driver.dart';
import 'package:spacepad/services/led/qbic_led_driver.dart';
import 'package:spacepad/services/led/sicp_led_driver.dart';

/// Drives the LED strips on the display housing from the room state.
///
/// A [LedDriver] speaks to the hardware: SICP for Philips signage displays, the local REST API for
/// Qbic panels. The dashboard asks for a colour every second; this class sends it only when it
/// changed, when the previous attempt failed a while ago, or when it is time to re-assert it (a
/// display that rebooted comes back with its strips off).
class LedService {
  LedService._() : this.withDriver(_detectDriver());

  /// Testing seam: [driver] replaces the hardware and [now] the clock.
  LedService.withDriver(FutureOr<LedDriver> driver, {DateTime Function()? now})
      : _driver = Future.value(driver),
        _now = now ?? DateTime.now;

  static final LedService instance = LedService._();

  /// How long a colour is trusted to still be on the strips before it is sent again.
  static const Duration reassertAfter = Duration(minutes: 5);

  /// How long to wait before retrying after a failed send, so a tablet whose strips are not
  /// reachable does not knock on the port every second.
  static const Duration retryAfter = Duration(seconds: 30);

  final Future<LedDriver> _driver;
  final DateTime Function() _now;

  LedColor? _lastColor;
  DateTime? _lastSentAt;
  bool _lastOk = false;
  bool _busy = false;

  /// The colour that belongs to a room state, as the test page let the customer approve them.
  ///
  /// Same precedence as the coloured border on the dashboard: a meeting about to start or end
  /// (or waiting for a check-in) is orange, a running meeting red, otherwise green.
  static LedColor colorFor(
      {required bool reserved,
      required bool transitioning,
      required bool checkInActive}) {
    if (transitioning || checkInActive) return LedColor.orange;
    if (reserved) return LedColor.red;
    return LedColor.green;
  }

  /// Puts [color] on the strips when that is not already known to be the case.
  ///
  /// [password] is the display's LED password from the portal, for drivers that need one.
  Future<void> apply(LedColor color, {String? password}) async {
    if (_busy) return;

    final now = _now();
    if (identical(color, _lastColor) && _lastSentAt != null) {
      final age = now.difference(_lastSentAt!);
      if (_lastOk && age < reassertAfter) return;
      if (!_lastOk && age < retryAfter) return;
    }

    _busy = true;
    try {
      final driver = await _driver;
      _lastOk = await driver.show(color, password: password);
    } catch (_) {
      _lastOk = false;
    } finally {
      _lastColor = color;
      _lastSentAt = _now();
      _busy = false;
    }
  }

  /// Qbic panels are recognised by their model name. Everything else gets SICP, the hardware this
  /// was first built for; a tablet without strips simply finds nobody listening.
  static Future<LedDriver> _detectDriver() async {
    if (Platform.isAndroid) {
      try {
        final model = (await DeviceInfoPlugin().androidInfo).model;
        if (QbicLedDriver.supportsModel(model)) return QbicLedDriver();
      } catch (_) {
        // No model to go by: fall back to SICP below.
      }
    }
    return SicpLedDriver();
  }
}
