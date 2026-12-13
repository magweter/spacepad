import 'dart:convert';

import 'package:http/http.dart' as http;

import 'config.dart';

class FixtureError implements Exception {
  final int status;
  final String body;
  FixtureError(this.status, this.body);

  @override
  String toString() => 'Fixture call failed ($status): $body';
}

/// A meeting as the fixture reports it from Google or Outlook.
class ProviderEvent {
  final String id;
  final String title;
  final String start;
  final String end;
  final bool allDay;

  ProviderEvent.fromJson(Map<String, dynamic> j)
      : id = j['id'] as String,
        title = j['title'] as String,
        start = j['start'] as String,
        end = j['end'] as String,
        allDay = j['allDay'] as bool;

  DateTime get startTime => DateTime.parse(start).toLocal();
  DateTime get endTime => DateTime.parse(end).toLocal();
}

/// Client for the backend's /e2e fixture routes (backend/routes/e2e.php), one method per route.
class Fixture {
  final E2EConfig config;
  final http.Client _http = http.Client();

  Fixture(this.config);

  String get _display => '/e2e/displays/${config.displayId}';

  Future<dynamic> _call(String method, String path, [Map<String, dynamic>? body]) async {
    final request = http.Request(method, Uri.parse('${config.baseUrl}$path'))
      ..headers.addAll({'X-E2E-Secret': config.secret, 'Accept': 'application/json', 'Content-Type': 'application/json'});
    if (body != null) request.body = jsonEncode(body);
    final response = await http.Response.fromStream(await _http.send(request).timeout(const Duration(seconds: 60)));
    if (response.statusCode >= 300) throw FixtureError(response.statusCode, response.body);
    return response.body.isEmpty ? null : jsonDecode(response.body);
  }

  String _iso(DateTime t) => t.toUtc().toIso8601String();

  String _date(DateTime t) => '${t.year}-${t.month.toString().padLeft(2, '0')}-${t.day.toString().padLeft(2, '0')}';

  Future<String> createProviderEvent(String title, DateTime start, DateTime end, {bool allDay = false}) async =>
      (await _call('POST', '$_display/provider-events', {
        'title': title,
        // An all-day meeting is a local date. As a UTC time, local midnight falls on the day before.
        'start': allDay ? _date(start) : _iso(start),
        'end': allDay ? _date(end) : _iso(end),
        'allDay': allDay,
      }))['id'] as String;

  Future<void> updateProviderEvent(String id, {String? title, DateTime? start, DateTime? end}) => _call('PATCH', '$_display/provider-events/${Uri.encodeComponent(id)}', {
        if (title != null) 'title': title,
        if (start != null) 'start': _iso(start),
        if (end != null) 'end': _iso(end),
      });

  /// Deletes the organiser's copies of every meeting titled [title] (an E2E title).
  Future<void> deleteProviderEventsTitled(String title) => _call('DELETE', '$_display/provider-events?title=${Uri.encodeQueryComponent(title)}');

  Future<void> deleteProviderEvent(String id) => _call('DELETE', '$_display/provider-events/${Uri.encodeComponent(id)}');

  /// What the room's calendar holds from yesterday to two days ahead.
  Future<List<ProviderEvent>> listProviderEvents() async {
    final from = Uri.encodeComponent(_iso(DateTime.now().subtract(const Duration(days: 1))));
    final to = Uri.encodeComponent(_iso(DateTime.now().add(const Duration(days: 2))));
    final json = await _call('GET', '$_display/provider-events?from=$from&to=$to');
    return [for (final e in json['events'] as List) ProviderEvent.fromJson(e as Map<String, dynamic>)];
  }

  Future<List<ProviderEvent>> providerEventsTitled(String title) async => (await listProviderEvents()).where((e) => e.title == title).toList();

  Future<String> connectCode() async => (await _call('POST', '$_display/connect-code'))['code'] as String;

  /// Books through the portal route; returns the portal's status code and JSON body.
  Future<({int status, Map<String, dynamic>? body})> portalBook(String title, DateTime start, DateTime end) async {
    final json = await _call('POST', '$_display/portal-book', {'title': title, 'start': _iso(start), 'end': _iso(end)});
    return (status: json['status'] as int, body: json['body'] as Map<String, dynamic>?);
  }

  /// Today's meetings as the portal schedule lists them.
  Future<List<Map<String, dynamic>>> portalSchedule() async {
    final now = DateTime.now();
    final date = '${now.year.toString().padLeft(4, '0')}-${now.month.toString().padLeft(2, '0')}-${now.day.toString().padLeft(2, '0')}';
    final offset = now.timeZoneOffset.inMinutes;
    final json = await _call('GET', '$_display/portal-schedule?date=$date&offset=$offset');
    return [for (final e in json['events'] as List) e as Map<String, dynamic>];
  }

  Future<void> setSettings({bool? booking, bool? checkIn, String? theme, bool? allDayBlocking, bool? extend, bool? futureBooking, bool? showTitle, bool? showOrganizer}) => _call('PUT', '$_display/settings', {
        if (showTitle != null) 'showTitle': showTitle,
        if (showOrganizer != null) 'showOrganizer': showOrganizer,
        if (booking != null) 'booking': booking,
        if (checkIn != null) 'checkIn': checkIn,
        if (theme != null) 'theme': theme,
        if (allDayBlocking != null) 'allDayBlocking': allDayBlocking,
        if (extend != null) 'extend': extend,
        if (futureBooking != null) 'futureBooking': futureBooking,
      });

  Future<void> restoreSettings() => _call('POST', '$_display/settings/restore');
  Future<void> pause() => _call('POST', '$_display/pause');
  Future<void> unpause() => _call('POST', '$_display/unpause');

  Future<bool> roomBusyNow() async => (await roomStatus())['busyNow'] as bool;

  /// Whether the room is held now or in the coming hour, and by what (`blocking`: title, start, end).
  Future<Map<String, dynamic>> roomStatus() async => await _call('GET', '$_display/room-status') as Map<String, dynamic>;
  Future<String> accountStatus() async => (await _call('GET', '$_display/account-status'))['status'] as String;

  Future<void> breakToken() => _call('POST', '$_display/break-token');
  Future<void> restoreToken() => _call('POST', '$_display/restore-token');
  Future<void> maintenance(bool on) => _call('POST', '/e2e/maintenance/${on ? 'on' : 'off'}');
  Future<Map<String, dynamic>> cleanup() async => (await _call('POST', '/e2e/cleanup')) as Map<String, dynamic>;
}
