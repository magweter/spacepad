import 'dart:convert';
import 'dart:io';

import 'package:http/http.dart' as http;
import 'package:spacepad/services/sicp_service.dart' show LedState;

/// An error answer from the panel. [signIn] tells that it came from signing in, which on a Qbic
/// panel means the password was not accepted.
class QbicHttpException extends HttpException {
  QbicHttpException(this.statusCode, {required this.signIn, super.uri})
      : super('Qbic API returned HTTP $statusCode');

  final int statusCode;
  final bool signIn;
}

/// The local REST API of a Qbic panel (TD-1050, TD-1060, TD-1070, ...), on the panel itself.
///
/// The API wants an OAuth token for the admin account; the token is kept and renewed with its
/// refresh token, or by signing in again. Every call opens its own client and closes it when done,
/// which also aborts a request that timed out. Errors never quote a response body or the password,
/// since either can hold a secret.
class QbicService {
  QbicService({
    http.Client Function()? client,
    this.timeout = const Duration(seconds: 2),
    Uri? baseUri,
  })  : _client = client ?? http.Client.new,
        baseUri = baseUri ?? defaultBaseUri;

  /// The panel's factory password, used while none is set.
  static const String defaultPassword = '12345678';

  static final Uri defaultBaseUri = Uri.parse('http://localhost:8080');

  final http.Client Function() _client;
  final Duration timeout;
  final Uri baseUri;

  String _password = defaultPassword;
  String? _authorization;
  String? _refreshToken;
  List<String>? _leds;

  /// Each request of the last calls as "METHOD /path STATUS", for a diagnostic log. Holds no
  /// bodies, tokens or passwords.
  final List<String> trace = [];

  /// Uses [password] from now on; null or empty means the factory password. A new password drops
  /// the token, which belongs to the old one.
  void usePassword(String? password) {
    final effective =
        password == null || password.isEmpty ? defaultPassword : password;
    if (effective == _password) return;
    _password = effective;
    _authorization = null;
    _refreshToken = null;
  }

  /// The names of the panel's LEDs. Asked once; [refresh] asks again (and signs in when needed).
  Future<List<String>> leds({bool refresh = false}) {
    return _withClient((client) async {
      if (refresh) _leds = null;
      return _leds ??= await _listLeds(client);
    });
  }

  /// Puts one colour on every LED of the panel.
  Future<void> setColor({required int r, required int g, required int b}) {
    return _withClient((client) async {
      final leds = _leds ??= await _listLeds(client);
      final body = jsonEncode({'red': r, 'green': g, 'blue': b});
      for (final led in leds) {
        await _authorized(client, 'POST', ['v1', 'led', led], body);
      }
    });
  }

  /// The colour each LED reports. All zeros reads as off.
  Future<Map<String, LedState>> readColors() {
    return _withClient((client) async {
      final leds = _leds ??= await _listLeds(client);
      final states = <String, LedState>{};
      for (final led in leds) {
        final data =
            _readObject(await _authorized(client, 'GET', ['v1', 'led', led]));
        final rgb = [data['red'], data['green'], data['blue']];
        if (rgb.any((v) => v is! int)) {
          throw const FormatException('Qbic API returned no colour');
        }
        final [r, g, b] = rgb.cast<int>();
        states[led] = LedState(on: r + g + b > 0, r: r, g: g, b: b);
      }
      return states;
    });
  }

  Future<T> _withClient<T>(Future<T> Function(http.Client client) run) async {
    trace.clear();
    final client = _client();
    try {
      return await run(client);
    } finally {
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

    final response = await _requestToken(client,
        {'grant_type': 'password', 'username': 'admin', 'password': _password});
    _ensureSuccess(response, _tokenPath);
    return _readToken(response);
  }

  static const List<String> _tokenPath = ['v1', 'oauth2', 'token'];

  Future<http.Response> _requestToken(
      http.Client client, Map<String, String> grant) {
    return _send(client, 'POST', _tokenPath, jsonEncode(grant), null);
  }

  String _readToken(http.Response response) {
    final data = _readObject(response);
    final accessToken = data['access_token'];
    if (accessToken is! String || accessToken.isEmpty) {
      throw HttpException('Qbic token response has no access token',
          uri: _uri(_tokenPath));
    }
    final refreshToken = data['refresh_token'];
    _refreshToken = refreshToken is String ? refreshToken : null;
    final tokenType = data['token_type'];
    return '${tokenType is String ? tokenType : 'Bearer'} $accessToken';
  }

  Future<http.Response> _send(http.Client client, String method,
      List<String> path, String? body, String? authorization) async {
    final request = http.Request(method, _uri(path))
      ..followRedirects = false
      ..headers['Content-Type'] = 'application/json';
    if (authorization != null) request.headers['Authorization'] = authorization;
    if (body != null) request.body = body;
    final line = '$method /${path.join('/')}';
    try {
      final response = await client
          .send(request)
          .then(http.Response.fromStream)
          .timeout(timeout);
      trace.add('$line ${response.statusCode}');
      return response;
    } catch (_) {
      trace.add('$line -');
      rethrow;
    }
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
      throw QbicHttpException(response.statusCode,
          signIn: identical(path, _tokenPath), uri: _uri(path));
    }
  }
}
