import 'dart:async';
import 'dart:io';

import 'package:device_info_plus/device_info_plus.dart';
import 'package:spacepad/models/led_color.dart';
import 'package:spacepad/services/led/led_driver.dart';
import 'package:spacepad/services/led/qbic_led_driver.dart';
import 'package:spacepad/services/led/sicp_led_driver.dart';

typedef _LedRequest = ({LedColor color, String? password});

/// Drives the LED strips on the display housing from the room state.
///
/// A [LedDriver] speaks to the hardware: SICP for Philips signage displays, the local REST API for
/// Qbic panels. The dashboard asks for a colour every second; this class sends it only when the
/// colour or password changed, when retrying a failure, or when it is time to re-assert it.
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

  _LedRequest? _lastAttempt;
  DateTime? _lastSentAt;
  bool _lastOk = false;
  _LedRequest? _pending;
  Future<void>? _sending;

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
  Future<void> apply(LedColor color, {String? password}) {
    // Keep only the latest state. Off and room-picker white have no later tick to resend them.
    _pending = (color: color, password: password);
    return _sending ??= _sendPending();
  }

  Future<void> _sendPending() async {
    try {
      while (_pending != null) {
        final request = _pending!;
        _pending = null;
        await _sendIfNeeded(request);
      }
    } finally {
      _sending = null;
    }
  }

  Future<void> _sendIfNeeded(_LedRequest request) async {
    if (request == _lastAttempt && _lastSentAt != null) {
      final age = _now().difference(_lastSentAt!);
      if (_lastOk && age < reassertAfter) return;
      if (!_lastOk && age < retryAfter) return;
    }

    try {
      final driver = await _driver;
      _lastOk = await driver.show(request.color, password: request.password);
    } catch (_) {
      _lastOk = false;
    }
    _lastAttempt = request;
    _lastSentAt = _now();
  }

  /// Qbic panels are recognised by their manufacturer, brand or model name. Everything else gets SICP, the hardware this
  /// was first built for; a tablet without strips simply finds nobody listening.
  static Future<LedDriver> _detectDriver() async {
    if (!Platform.isAndroid) return const SicpLedDriver();
    try {
      final info = await DeviceInfoPlugin().androidInfo;
      return driverFor(
          manufacturer: info.manufacturer,
          brand: info.brand,
          model: info.model);
    } catch (_) {
      // No model to go by: SICP, as before Qbic was supported.
      return const SicpLedDriver();
    }
  }

  /// The driver for an Android device, by what it says about itself.
  static LedDriver driverFor(
      {String manufacturer = '', String brand = '', String model = ''}) {
    if (QbicLedDriver.supportsDevice(
        manufacturer: manufacturer, brand: brand, model: model)) {
      return QbicLedDriver();
    }
    return const SicpLedDriver();
  }
}
