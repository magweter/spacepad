import 'package:http/http.dart' as http;
import 'package:spacepad/models/led_color.dart';
import 'package:spacepad/services/led/led_driver.dart';
import 'package:spacepad/services/qbic_service.dart';

/// Qbic panels (TD-1050, TD-1060, TD-1070, ...): the LEDs sit behind the panel's local REST API,
/// spoken by [QbicService]. Every colour goes to each LED the panel lists.

class QbicLedDriver implements LedDriver {
  QbicLedDriver(
      {http.Client Function()? client,
      Duration timeout = const Duration(seconds: 2)})
      : _api = QbicService(client: client, timeout: timeout);

  /// The panel's factory password, used while none is set in the portal.
  static const String defaultPassword = QbicService.defaultPassword;

  static final Uri baseUri = QbicService.defaultBaseUri;

  /// Qbic's model names: "TD-1060 Slim", "TD-1070 Lite", "Qbic TD-1050 Pro".
  static final RegExp _model = RegExp(r'^(qbic)?td\d{4}');

  /// Whether the Android device info says this is a Qbic panel. Not limited to the models we
  /// tested, so a newer panel with the same API works too; one without it fails like any panel
  /// that does not answer.
  static bool supportsDevice(
      {String manufacturer = '', String brand = '', String model = ''}) {
    String norm(String value) =>
        value.toLowerCase().replaceAll(RegExp(r'[\s_-]'), '');
    return norm(manufacturer).contains('qbic') ||
        norm(brand).contains('qbic') ||
        _model.hasMatch(norm(model));
  }

  final QbicService _api;

  @override
  Future<bool> show(LedColor color, {String? password}) async {
    _api.usePassword(password);
    await _api.setColor(
      r: color.on ? color.r : 0,
      g: color.on ? color.g : 0,
      b: color.on ? color.b : 0,
    );
    return true;
  }
}
