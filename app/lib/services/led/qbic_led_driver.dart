import 'dart:convert';
import 'dart:io';

import 'package:http/http.dart' as http;
import 'package:spacepad/models/led_color.dart';
import 'package:spacepad/services/led/led_driver.dart';

/// Qbic panels (TD-1050, TD-1060, TD-1070, ...): the LEDs sit behind the panel's local REST API on
/// port 8080.
///
/// The API wants an OAuth token for the admin account. The panel lists its LEDs once; every
/// colour is then sent to each of them.
class QbicLedDriver implements LedDriver {
  QbicLedDriver(
      {http.Client Function()? client,
      this.timeout = const Duration(seconds: 2)})
      : _client = client ?? http.Client.new;

  /// The panel's factory password, used while none is set in the portal.
  static const String defaultPassword = '12345678';

  static final Uri baseUri = Uri.parse('http://localhost:8080');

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

  final http.Client Function() _client;
  final Duration timeout;

  String? _password;
  String? _authorization;
  String? _refreshToken;
  List<String>? _leds;

  @override
  Future<bool> show(LedColor color, {String? password}) async {
    final effective =
        password == null || password.isEmpty ? defaultPassword : password;
    if (effective != _password) {
      // A token belongs to the password it was issued for.
      _password = effective;
      _authorization = null;
      _refreshToken = null;
    }

    final client = _client();
    try {
      final leds = _leds ??= await _listLeds(client);
      final body = jsonEncode({
        'red': color.on ? color.r : 0,
        'green': color.on ? color.g : 0,
        'blue': color.on ? color.b : 0,
      });
      for (final led in leds) {
        await _authorized(client, 'POST', ['v1', 'led', led], body);
      }
      return true;
    } finally {
      // Closing also aborts a request that timed out, before the next colour is sent.
      client.close();
    }
  }

  Future<List<String>> _listLeds(http.Client client) async {
    final response = await _authorized(client, 'GET', ['v1', 'led']);
    final results = _readObject(response)['results'];
    final leds = results is List
        ? results.whereType<String>().where((name) => name.isNotEmpty).toList()
        : <String>[];
    if (leds.isEmpty) {
      throw HttpException('Qbic panel reports no LEDs',
          uri: _uri(['v1', 'led']));
    }
    return leds;
  }

  Future<http.Response> _authorized(
      http.Client client, String method, List<String> path,
      [String? body]) async {
    _authorization ??= await _authenticate(client);
    var response = await _send(client, method, path, body, _authorization);
    if (response.statusCode == HttpStatus.unauthorized) {
      _authorization = await _authenticate(client);
      response = await _send(client, method, path, body, _authorization);
    }
    _ensureSuccess(response, path);
    return response;
  }

  /// Renews the token with the refresh token when there is one, else signs in with the password.
  Future<String> _authenticate(http.Client client) async {
    _authorization = null;
    final refreshToken = _refreshToken;
    _refreshToken = null;

    if (refreshToken != null) {
      final response = await _requestToken(client,
          {'grant_type': 'refresh_token', 'refresh_token': refreshToken});
      if (_isSuccess(response)) return _readToken(response);
    }

    final response = await _requestToken(client, {
      'grant_type': 'password',
      'username': 'admin',
      'password': _password!
    });
    _ensureSuccess(response, ['v1', 'oauth2', 'token']);
    return _readToken(response);
  }

  Future<http.Response> _requestToken(
      http.Client client, Map<String, String> grant) {
    return _send(
        client, 'POST', ['v1', 'oauth2', 'token'], jsonEncode(grant), null);
  }

  String _readToken(http.Response response) {
    final data = _readObject(response);
    final accessToken = data['access_token'];
    if (accessToken is! String || accessToken.isEmpty) {
      throw HttpException('Qbic token response has no access token',
          uri: _uri(['v1', 'oauth2', 'token']));
    }
    final refreshToken = data['refresh_token'];
    _refreshToken = refreshToken is String ? refreshToken : null;
    final tokenType = data['token_type'];
    return '${tokenType is String ? tokenType : 'Bearer'} $accessToken';
  }

  Future<http.Response> _send(http.Client client, String method,
      List<String> path, String? body, String? authorization) {
    final request = http.Request(method, _uri(path))
      ..followRedirects = false
      ..headers['Content-Type'] = 'application/json';
    if (authorization != null) request.headers['Authorization'] = authorization;
    if (body != null) request.body = body;
    return client.send(request).then(http.Response.fromStream).timeout(timeout);
  }

  Uri _uri(List<String> path) => baseUri.replace(pathSegments: path);

  static Map<String, dynamic> _readObject(http.Response response) {
    try {
      final data = jsonDecode(response.body);
      if (data is Map<String, dynamic>) return data;
    } on FormatException {
      // The decoder's own message quotes the body, which can hold a token.
      throw const FormatException('Qbic API returned invalid JSON');
    }
    throw const FormatException('Qbic API returned no JSON object');
  }

  static bool _isSuccess(http.Response response) =>
      response.statusCode >= 200 && response.statusCode < 300;

  void _ensureSuccess(http.Response response, List<String> path) {
    if (!_isSuccess(response)) {
      throw HttpException('Qbic API returned HTTP ${response.statusCode}',
          uri: _uri(path));
    }
  }
}
