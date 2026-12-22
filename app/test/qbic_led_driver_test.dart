import 'dart:async';
import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:spacepad/models/led_color.dart';
import 'package:spacepad/services/led/qbic_led_driver.dart';

void main() {
  test('recognises any Qbic panel by its model name', () {
    for (final model in [
      'TD-1050',
      'TD-1060 Slim',
      'Qbic TD-1060 Pro',
      'td1060_slim',
      'TD-1070',
      'TD-1070 Lite',
    ]) {
      expect(QbicLedDriver.supportsDevice(model: model), isTrue, reason: model);
    }
    for (final model in ['Pixel 8', '10BDL3051T', 'SM-T510']) {
      expect(QbicLedDriver.supportsDevice(model: model), isFalse,
          reason: model);
    }
  });

  test('recognises a Qbic panel by its manufacturer or brand', () {
    expect(QbicLedDriver.supportsDevice(manufacturer: 'Qbic', model: 'rk3566'),
        isTrue);
    expect(QbicLedDriver.supportsDevice(brand: 'QBIC', model: 'X'), isTrue);
    expect(
        QbicLedDriver.supportsDevice(
            manufacturer: 'Philips', brand: 'Philips', model: '10BDL4551T'),
        isFalse);
  });

  group('show', () {
    late List<String> log;
    late List<Object?> bodies;
    late String panelPassword;
    late bool expireNextToken;

    http.Client panel() => MockClient((request) async {
          final auth = request.headers['Authorization'];
          log.add('${request.method} ${request.url.path} ${auth ?? '-'}');
          expect(request.url.origin, 'http://localhost:8080');

          if (request.url.path == '/v1/oauth2/token') {
            final grant = jsonDecode(request.body) as Map;
            final ok = grant['grant_type'] == 'password'
                ? grant['username'] == 'admin' &&
                    grant['password'] == panelPassword
                : grant['refresh_token'] == 'r1';
            if (!ok) return http.Response('{"detail":"Invalid_client"}', 400);
            return http.Response(
                jsonEncode({
                  'access_token': 't${log.length}',
                  'refresh_token': 'r1',
                  'token_type': 'Bearer'
                }),
                200);
          }
          if (auth == null || expireNextToken) {
            expireNextToken = false;
            return http.Response('{"detail":"Invalid Authorization"}', 401);
          }
          if (request.url.path == '/v1/led') {
            return http.Response('{"results":["front_led","side_led"]}', 200);
          }
          bodies.add(jsonDecode(request.body));
          return http.Response('{}', 200);
        });

    setUp(() {
      log = [];
      bodies = [];
      panelPassword = QbicLedDriver.defaultPassword;
      expireNextToken = false;
    });

    test(
        'signs in with the factory password, finds the LEDs and reuses the token',
        () async {
      final driver = QbicLedDriver(client: panel);

      expect(await driver.show(LedColor.red), isTrue);
      expect(await driver.show(LedColor.off, password: ''), isTrue);

      expect(log, [
        'POST /v1/oauth2/token -',
        'GET /v1/led Bearer t1',
        'POST /v1/led/front_led Bearer t1',
        'POST /v1/led/side_led Bearer t1',
        'POST /v1/led/front_led Bearer t1',
        'POST /v1/led/side_led Bearer t1',
      ]);
      expect(bodies, [
        {'red': 255, 'green': 0, 'blue': 0},
        {'red': 255, 'green': 0, 'blue': 0},
        {'red': 0, 'green': 0, 'blue': 0},
        {'red': 0, 'green': 0, 'blue': 0},
      ]);
    });

    test('renews an expired token and retries once', () async {
      final driver = QbicLedDriver(client: panel);
      await driver.show(LedColor.green);
      log.clear();

      expireNextToken = true;
      await driver.show(LedColor.green);

      expect(log, [
        'POST /v1/led/front_led Bearer t1',
        'POST /v1/oauth2/token -',
        'POST /v1/led/front_led Bearer t2',
        'POST /v1/led/side_led Bearer t2',
      ]);
    });

    test('signs in again when the password from the portal changes', () async {
      final driver = QbicLedDriver(client: panel);
      await driver.show(LedColor.green);

      panelPassword = 'changed';
      log.clear();
      await driver.show(LedColor.green, password: 'changed');

      expect(log.first, 'POST /v1/oauth2/token -');
    });

    test('a rejected password fails without quoting it', () async {
      final driver = QbicLedDriver(client: panel);

      await expectLater(
        driver.show(LedColor.green, password: 'wrong'),
        throwsA(isA<HttpException>()
            .having((e) => e.message, 'message', contains('HTTP 400'))
            .having((e) => e.toString(), 'text', isNot(contains('wrong')))),
      );
    });

    test('an invalid response never ends up in the error, it can hold a token',
        () async {
      final driver = QbicLedDriver(
          client: () => MockClient(
              (_) async => http.Response('{"access_token":"sensitive"', 200)));

      await expectLater(
        driver.show(LedColor.green),
        throwsA(isA<FormatException>()
            .having((e) => e.toString(), 'text', isNot(contains('sensitive')))),
      );
    });

    test('gives up after the timeout and closes the connection', () async {
      final client = _ClosingClient((_) => Completer<http.Response>().future);
      final driver = QbicLedDriver(
          client: () => client, timeout: const Duration(milliseconds: 10));

      await expectLater(
          driver.show(LedColor.green), throwsA(isA<TimeoutException>()));
      expect(client.closed, isTrue);
    });
  });
}

class _ClosingClient extends MockClient {
  _ClosingClient(super.fn);

  bool closed = false;

  @override
  void close() {
    closed = true;
    super.close();
  }
}
