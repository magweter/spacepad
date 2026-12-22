import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:spacepad/services/qbic_service.dart';

void main() {
  late Map<String, List<int>> colours;
  late String password;

  http.Client panel() => MockClient((request) async {
        if (request.url.path == '/v1/oauth2/token') {
          final grant = jsonDecode(request.body) as Map;
          if (grant['password'] != password) {
            return http.Response('{"detail":"Invalid_client"}', 400);
          }
          return http.Response(
              '{"access_token":"secret-token","token_type":"Bearer"}', 200);
        }
        if (request.headers['Authorization'] != 'Bearer secret-token') {
          return http.Response('{}', 401);
        }
        if (request.url.path == '/v1/led') {
          return http.Response('{"results":["front_led","side_led"]}', 200);
        }
        final led = request.url.pathSegments.last;
        if (request.method == 'POST') {
          final body = jsonDecode(request.body) as Map;
          colours[led] = [body['red'], body['green'], body['blue']];
          return http.Response('{}', 200);
        }
        final [r, g, b] = colours[led] ?? [0, 0, 0];
        return http.Response(
            jsonEncode({'red': r, 'green': g, 'blue': b}), 200);
      });

  setUp(() {
    colours = {};
    password = QbicService.defaultPassword;
  });

  test('sets and reads back the colour of every LED', () async {
    final api = QbicService(client: panel);
    await api.setColor(r: 255, g: 128, b: 0);

    final states = await api.readColors();
    expect(states.keys, ['front_led', 'side_led']);
    expect(states['side_led']!.hex, '#FF8000');
    expect(states['side_led']!.on, isTrue);

    await api.setColor(r: 0, g: 0, b: 0);
    expect((await api.readColors())['front_led']!.on, isFalse);
  });

  test('lists the LEDs again on request', () async {
    final api = QbicService(client: panel);
    expect(await api.leds(), ['front_led', 'side_led']);
    expect(await api.leds(refresh: true), ['front_led', 'side_led']);
    expect(api.trace, ['GET /v1/led 200']);
  });

  test('the trace holds no password or token', () async {
    password = 'panel secret';
    final api = QbicService(client: panel)..usePassword('panel secret');
    await api.setColor(r: 0, g: 255, b: 0);

    expect(api.trace, [
      'POST /v1/oauth2/token 200',
      'GET /v1/led 200',
      'POST /v1/led/front_led 200',
      'POST /v1/led/side_led 200',
    ]);
    expect(api.trace.join(), isNot(contains('secret')));
  });

  test('a rejected password is told apart from other errors', () async {
    final api = QbicService(client: panel)..usePassword('wrong');
    await expectLater(
      api.leds(),
      throwsA(isA<QbicHttpException>()
          .having((e) => e.signIn, 'signIn', isTrue)
          .having((e) => e.statusCode, 'statusCode', 400)),
    );

    final broken = QbicService(
        client: () => MockClient((request) async =>
            request.url.path == '/v1/oauth2/token'
                ? http.Response('{"access_token":"t"}', 200)
                : http.Response('{}', 500)));
    await expectLater(
      broken.leds(),
      throwsA(isA<QbicHttpException>()
          .having((e) => e.signIn, 'signIn', isFalse)
          .having((e) => e.statusCode, 'statusCode', 500)),
    );
  });

  test('an unexpected colour answer is a format error', () async {
    final api = QbicService(
        client: () => MockClient((request) async => switch (request.url.path) {
              '/v1/oauth2/token' => http.Response('{"access_token":"t"}', 200),
              '/v1/led' => http.Response('{"results":["front_led"]}', 200),
              _ => http.Response('{"colour":"red"}', 200),
            }));
    await expectLater(api.readColors(), throwsA(isA<FormatException>()));
  });

  test('an error keeps HttpException for callers that expect it', () {
    expect(QbicHttpException(400, signIn: true), isA<HttpException>());
  });
}
