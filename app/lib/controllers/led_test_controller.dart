import 'dart:async';
import 'dart:io';

import 'package:device_info_plus/device_info_plus.dart';
import 'package:flutter/material.dart';
import 'package:get/get.dart';
import 'package:http/http.dart' as http;
import 'package:intl/intl.dart';
import 'package:spacepad/build_flags.dart';
import 'package:spacepad/models/led_color.dart';
import 'package:spacepad/services/led/qbic_led_driver.dart';
import 'package:spacepad/services/led/sicp_led_driver.dart';
import 'package:spacepad/services/qbic_service.dart';
import 'package:spacepad/services/sicp_service.dart';

enum LedConnection { notTested, checking, connected, unreachable }

/// The two kinds of LED hardware the test page can talk to.
enum LedHardware { philips, qbic }

class LedLogEntry {
  final DateTime time;
  final String action;
  final bool ok;
  final String result;

  /// What went over the wire: SICP bytes, or the Qbic requests with their status codes.
  final String detail;

  const LedLogEntry(
      {required this.time,
      required this.action,
      required this.ok,
      required this.result,
      this.detail = ''});

  String get timeLabel => DateFormat('HH:mm:ss').format(time);
}

/// One command's outcome, whichever hardware ran it.
class _Outcome {
  final bool ok;

  /// Whether the hardware answered at all, even with an error.
  final bool answered;
  final String result;
  final String detail;
  final Map<String, LedState> states;

  const _Outcome(
      {required this.ok,
      required this.answered,
      required this.result,
      this.detail = '',
      this.states = const {}});
}

class LedTestController extends GetxController {
  static const int maxLogEntries = 20;

  final Rx<LedHardware> hardware = Rx(LedHardware.philips);

  // Philips (SICP), starting from the values the live integration uses.
  final TextEditingController host =
      TextEditingController(text: SicpLedDriver.host);
  final TextEditingController port =
      TextEditingController(text: '${SicpLedDriver.defaultPort}');
  final TextEditingController monitorId =
      TextEditingController(text: '${SicpLedDriver.monitorId}');

  // Qbic
  final TextEditingController qbicHost =
      TextEditingController(text: QbicService.defaultBaseUri.host);
  final TextEditingController qbicPort =
      TextEditingController(text: '${QbicService.defaultBaseUri.port}');
  final TextEditingController qbicPassword = TextEditingController();

  final RxBool busy = RxBool(false);
  final Rx<LedConnection> connection = Rx(LedConnection.notTested);
  final Rx<LedLogEntry?> lastResult = Rx(null);

  /// What the hardware says its LEDs show: one entry for a Philips display, one per LED for Qbic.
  final RxMap<String, LedState> reportedStates = RxMap();
  final RxString reportedError = RxString('');

  /// The LEDs a Qbic panel listed on the last connection test.
  final RxList<String> qbicLeds = RxList();
  final RxList<LedLogEntry> log = RxList();
  final RxString device = RxString('-');
  final RxString androidVersion = RxString('-');

  QbicService? _qbic;
  Uri? _qbicUri;

  String get appVersion => appVersionDefine.isEmpty ? '-' : appVersionDefine;

  @override
  void onInit() {
    super.onInit();
    _start();
  }

  Future<void> _start() async {
    await _loadDeviceInfo();
    await testConnection();
  }

  @override
  void onClose() {
    // No "off" command here: the LED keeps the last colour when leaving the page.
    for (final c in [host, port, monitorId, qbicHost, qbicPort, qbicPassword]) {
      c.dispose();
    }
    super.onClose();
  }

  void selectHardware(LedHardware value) {
    if (busy.value || hardware.value == value) return;
    hardware.value = value;
    connection.value = LedConnection.notTested;
    reportedStates.clear();
    reportedError.value = '';
    qbicLeds.clear();
    testConnection();
  }

  Future<void> testConnection() async {
    if (busy.value) return;

    connection.value = LedConnection.checking;
    qbicLeds.clear();
    final outcome = await _run('led_action_test'.tr,
        () => hardware.value == LedHardware.qbic ? _qbicTest() : _sicpTest());
    connection.value = outcome != null && outcome.answered
        ? LedConnection.connected
        : LedConnection.unreachable;
  }

  Future<void> setColor(LedColor color) async {
    final outcome = await _run(
      'led_action_set'.trParams({'color': color.label.tr}),
      () => hardware.value == LedHardware.qbic
          ? _qbicSet(color)
          : _sicpSet(color),
    );
    _updateConnection(outcome);
  }

  Future<void> readStatus() async {
    final outcome = await _run('led_action_read'.tr,
        () => hardware.value == LedHardware.qbic ? _qbicRead() : _sicpRead());
    _updateConnection(outcome);
    if (outcome == null) return;

    reportedStates
      ..clear()
      ..addAll(outcome.states);
    reportedError.value = outcome.states.isEmpty ? outcome.result : '';
  }

  void _updateConnection(_Outcome? outcome) {
    if (outcome == null) return;
    connection.value =
        outcome.answered ? LedConnection.connected : LedConnection.unreachable;
  }

  /// Runs one command when the fields are valid and nothing else is running, and logs it.
  Future<_Outcome?> _run(
      String action, Future<_Outcome> Function()? Function() pick) async {
    if (busy.value) return null;

    final command = pick();
    if (command == null) {
      final message = hardware.value == LedHardware.qbic
          ? 'led_invalid_settings_qbic'.tr
          : 'led_invalid_settings'.tr;
      _addLog(LedLogEntry(
          time: DateTime.now(), action: action, ok: false, result: message));
      if (connection.value == LedConnection.checking) {
        connection.value = LedConnection.unreachable;
      }
      return null;
    }

    busy.value = true;
    try {
      final outcome = await command();
      _addLog(LedLogEntry(
          time: DateTime.now(),
          action: action,
          ok: outcome.ok,
          result: outcome.result,
          detail: outcome.detail));
      return outcome;
    } finally {
      busy.value = false;
    }
  }

  // Philips (SICP)

  ({String host, int port, int id})? get _sicpTarget {
    final h = host.text.trim();
    final p = int.tryParse(port.text.trim());
    final id = int.tryParse(monitorId.text.trim());
    if (h.isEmpty ||
        p == null ||
        p < 1 ||
        p > 65535 ||
        id == null ||
        id < 0 ||
        id > 255) {
      return null;
    }
    return (host: h, port: p, id: id);
  }

  Future<_Outcome> Function()? _sicpTest() {
    final t = _sicpTarget;
    if (t == null) return null;
    // Any well-formed reply, even "not supported", proves the display answers SICP.
    return () async =>
        _fromSicp(await SicpService.instance.getLed(t.host, t.port, t.id));
  }

  Future<_Outcome> Function()? _sicpSet(LedColor color) {
    final t = _sicpTarget;
    if (t == null) return null;
    return () async => _fromSicp(await SicpService.instance.setLed(
        t.host, t.port, t.id,
        on: color.on, r: color.r, g: color.g, b: color.b));
  }

  Future<_Outcome> Function()? _sicpRead() {
    final t = _sicpTarget;
    if (t == null) return null;
    return () async =>
        _fromSicp(await SicpService.instance.getLed(t.host, t.port, t.id));
  }

  _Outcome _fromSicp(SicpResult result) {
    final answered = result.status != SicpStatus.unreachable &&
        result.status != SicpStatus.timeout &&
        result.status != SicpStatus.invalid;
    return _Outcome(
      ok: result.ok,
      answered: answered,
      result: _describeSicp(result),
      detail: 'TX ${result.tx}   RX ${result.rx.isEmpty ? '-' : result.rx}',
      states: result.led == null ? const {} : {'': result.led!},
    );
  }

  String _describeSicp(SicpResult result) {
    switch (result.status) {
      case SicpStatus.ack:
        return 'led_success'.tr;
      case SicpStatus.ledReport:
        final led = result.led!;
        return led.on
            ? 'led_status_on'.trParams({'color': led.hex})
            : 'led_status_off'.tr;
      case SicpStatus.unreachable:
        return 'led_failed'.trParams({'reason': 'led_reason_unreachable'.tr});
      case SicpStatus.timeout:
        return 'led_failed'.trParams({'reason': 'led_reason_timeout'.tr});
      case SicpStatus.nack:
        return 'led_failed'.trParams({'reason': 'led_reason_nack'.tr});
      case SicpStatus.nav:
        return 'led_failed'.trParams({'reason': 'led_reason_nav'.tr});
      case SicpStatus.invalid:
        return 'led_failed'.trParams({'reason': 'led_reason_invalid'.tr});
    }
  }

  // Qbic

  /// The API client for the address and port in the fields, kept while they stay the same so the
  /// token is reused. Null when the fields are invalid.
  QbicService? get _qbicApi {
    final h = qbicHost.text.trim();
    final p = int.tryParse(qbicPort.text.trim());
    if (h.isEmpty || p == null || p < 1 || p > 65535) return null;

    final uri = Uri(scheme: 'http', host: h, port: p);
    if (uri != _qbicUri) {
      _qbicUri = uri;
      _qbic = QbicService(baseUri: uri);
    }
    return _qbic!..usePassword(qbicPassword.text);
  }

  Future<_Outcome> Function()? _qbicTest() {
    final api = _qbicApi;
    if (api == null) return null;
    return () => _qbicCall(api, () async {
          final leds = await api.leds(refresh: true);
          qbicLeds.assignAll(leds);
          return _Outcome(
              ok: true,
              answered: true,
              result: 'led_leds_found'.trParams({'leds': leds.join(', ')}));
        });
  }

  Future<_Outcome> Function()? _qbicSet(LedColor color) {
    final api = _qbicApi;
    if (api == null) return null;
    return () => _qbicCall(api, () async {
          await api.setColor(
              r: color.on ? color.r : 0,
              g: color.on ? color.g : 0,
              b: color.on ? color.b : 0);
          return _Outcome(ok: true, answered: true, result: 'led_success'.tr);
        });
  }

  Future<_Outcome> Function()? _qbicRead() {
    final api = _qbicApi;
    if (api == null) return null;
    return () => _qbicCall(api, () async {
          final states = await api.readColors();
          final summary = states.entries
              .map((e) => '${e.key}: ${e.value.on ? 'led_status_on'.trParams({
                      'color': e.value.hex
                    }) : 'led_status_off'.tr}')
              .join(', ');
          return _Outcome(
              ok: true, answered: true, result: summary, states: states);
        });
  }

  /// Runs a Qbic call and turns any failure into a reason a customer can read.
  Future<_Outcome> _qbicCall(
      QbicService api, Future<_Outcome> Function() call) async {
    try {
      final outcome = await call();
      return _Outcome(
          ok: outcome.ok,
          answered: true,
          result: outcome.result,
          detail: api.trace.join('   '),
          states: outcome.states);
    } catch (e) {
      final (reason, answered) = switch (e) {
        QbicHttpException(signIn: true, statusCode: 400 || 401 || 403) => (
            'led_reason_password'.tr,
            true
          ),
        QbicHttpException(:final statusCode) => (
            'led_reason_http'.trParams({'code': '$statusCode'}),
            true
          ),
        HttpException(message: final m) when m.contains('no LEDs') => (
            'led_reason_no_leds'.tr,
            true
          ),
        TimeoutException() => ('led_reason_timeout'.tr, false),
        SocketException() || http.ClientException() => (
            'led_reason_unreachable'.tr,
            false
          ),
        FormatException() => ('led_reason_invalid'.tr, true),
        _ => ('led_reason_invalid'.tr, false),
      };
      return _Outcome(
          ok: false,
          answered: answered,
          result: 'led_failed'.trParams({'reason': reason}),
          detail: api.trace.join('   '));
    }
  }

  void _addLog(LedLogEntry entry) {
    lastResult.value = entry;
    log.insert(0, entry);
    if (log.length > maxLogEntries) log.removeRange(maxLogEntries, log.length);
  }

  /// Fills in the device lines and picks the hardware this device most likely has.
  Future<void> _loadDeviceInfo() async {
    if (!Platform.isAndroid) {
      androidVersion.value = Platform.operatingSystemVersion;
      return;
    }

    try {
      final info = await DeviceInfoPlugin().androidInfo;
      device.value = '${info.manufacturer} ${info.model}';
      androidVersion.value =
          '${info.version.release} (SDK ${info.version.sdkInt})';
      if (QbicLedDriver.supportsDevice(
          manufacturer: info.manufacturer,
          brand: info.brand,
          model: info.model)) {
        hardware.value = LedHardware.qbic;
      }
    } catch (_) {
      // Diagnostics only; leave the placeholders.
    }
  }
}
