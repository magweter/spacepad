import 'package:spacepad/models/led_color.dart';
import 'package:spacepad/services/led/led_driver.dart';
import 'package:spacepad/services/sicp_service.dart';

/// Philips signage displays: SICP on the loopback address with the Philips defaults (port 5000,
/// monitor 1), the same values the LED test page starts with.
class SicpLedDriver implements LedDriver {
  static const String host = '127.0.0.1';
  static const int port = 5000;
  static const int monitorId = 1;

  @override
  Future<bool> show(LedColor color, {String? password}) async {
    final result = await SicpService.instance.setLed(host, port, monitorId,
        on: color.on, r: color.r, g: color.g, b: color.b);
    return result.ok;
  }
}
