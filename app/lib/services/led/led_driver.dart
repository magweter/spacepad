import 'package:spacepad/models/led_color.dart';

/// Puts a colour on the LED strips of one kind of display. [LedService] decides when to send.
abstract class LedDriver {
  /// Shows [color] and tells whether the display confirmed it. A failure may also throw.
  ///
  /// [password] is the one set for the display in the portal, for displays whose LEDs sit behind
  /// a local API that asks for one. Null when nothing is set.
  Future<bool> show(LedColor color, {String? password});
}
