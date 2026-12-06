import 'package:dropdown_button2/dropdown_button2.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:get/get.dart';
import 'package:integration_test/integration_test.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:spacepad/components/action_button.dart';
import 'package:spacepad/main.dart' as app;

import 'config.dart';
import 'fixture.dart';
import 'wait.dart';

final config = E2EConfig.fromEnvironment();
final fixture = Fixture(config);

/// The status headline on the dashboard.
final statusTitle = find.byKey(const ValueKey('status-title'));

/// A dashboard button by its translation key, as passed to ActionButton.text ('book_now', 'check_in').
Finder actionButton(String key) => find.byWidgetPredicate((w) => w is ActionButton && w.text == key);

/// The headline reads [text] (a translated status, or a meeting title when titles are shown).
Finder statusReads(String text) => find.descendant(of: statusTitle, matching: textContaining(text));

/// Runs the flows of one provider in order inside a single app session, and reports each one
/// on its own line for the runner: `E2E-RESULT <pass|fail|skip> <provider> <flow> <seconds>`.
/// A failed flow does not stop the others; a flow that [needs] a failed one is skipped.
/// Thrown by a flow that cannot be checked for a reason outside Spacepad, such as a room that
/// declines the test meeting. Reported as skipped with the reason, not as a failure.
class FlowSkipped implements Exception {
  final String reason;
  FlowSkipped(this.reason);

  @override
  String toString() => 'skipped: $reason';
}

class FlowRun {
  final WidgetTester tester;
  final Map<String, bool> _passed = {};
  final List<String> failures = [];

  FlowRun(this.tester);

  static const _only = String.fromEnvironment('E2E_ONLY');
  static const _skip = String.fromEnvironment('E2E_SKIP');

  /// Pairing is the precondition of every other flow, so --only and --skip never leave it out.
  bool _selected(String name) =>
      name == 'pair' || (_only.isEmpty || _only.split(',').contains(name)) && !_skip.split(',').contains(name);

  Future<void> flow(String name, Future<void> Function() body, {List<String> needs = const []}) async {
    if (!_selected(name)) {
      _report('skip', name, 0, 'not selected');
      return;
    }
    final missing = needs.where((n) => _passed[n] != true).toList();
    if (missing.isNotEmpty) {
      _report('skip', name, 0, 'needs ${missing.join(', ')}');
      _passed[name] = false;
      return;
    }
    final started = DateTime.now();
    try {
      await body();
      _passed[name] = true;
      _report('pass', name, DateTime.now().difference(started).inSeconds);
    } on FlowSkipped catch (e) {
      _passed[name] = false;
      _report('skip', name, DateTime.now().difference(started).inSeconds, e.reason);
    } catch (e, stack) {
      _passed[name] = false;
      failures.add('$name: $e');
      // ignore: avoid_print
      print('E2E-STACK $name\n${stack.toString().split('\n').take(12).join('\n')}');
      _report('fail', name, DateTime.now().difference(started).inSeconds, e.toString().split('\n').take(6).join(' | '));
    }
  }

  void _report(String verdict, String name, int secs, [String detail = '']) {
    // ignore: avoid_print
    print('E2E-RESULT $verdict ${config.provider} $name $secs $detail');
  }

  /// Fails the test once all flows ran, listing every failed flow.
  void finish() {
    if (failures.isNotEmpty) fail('${failures.length} flow(s) failed:\n${failures.join('\n')}');
  }
}

/// A screenshot name for a flow: `<runId>-<provider>-<flow>`.
String shot(String flow) => '${config.runId}-${config.provider}-$flow';

/// Starts the app fresh and pairs it through the real login screen with a new connect code,
/// then picks the E2E display and waits for its dashboard.
Future<void> launchAndPair(WidgetTester tester) async {
  IntegrationTestWidgetsFlutterBinding.ensureInitialized();
  (await SharedPreferences.getInstance()).clear();

  await app.main();
  await waitFor(tester, find.byKey(const ValueKey('login-code')), name: '${config.runId}-${config.provider}-login');

  await tapSettled(tester, find.byKey(const ValueKey('login-self-hosted')));
  await tester.pumpAndSettle();
  await tester.enterText(find.byKey(const ValueKey('login-url')), config.baseUrl);
  await tester.pumpAndSettle();

  // Pinput takes the code through its own hidden field; enterText focuses it.
  final code = await fixture.connectCode();
  await tester.enterText(find.descendant(of: find.byKey(const ValueKey('login-code')), matching: find.byType(EditableText)), code);
  await tester.pumpAndSettle();

  // Close the keyboard and let the page stop scrolling: a scrolling page ignores taps.
  FocusManager.instance.primaryFocus?.unfocus();
  await tester.pumpAndSettle();
  final submit = find.byKey(const ValueKey('login-submit'));
  await tester.ensureVisible(submit);
  await tester.pumpAndSettle();
  await tester.tap(submit);
  await waitFor(tester, find.text('select_display'.tr), name: '${config.runId}-${config.provider}-pick');

  // The hint text itself takes no taps; the dropdown around it does.
  await tapSettled(tester, find.byWidgetPredicate((w) => w is DropdownButtonFormField2));
  await tester.pumpAndSettle();
  await tapSettled(tester, find.text(config.displayName).last);
  await tester.pumpAndSettle();
  await tapSettled(tester, find.widgetWithText(ElevatedButton, 'continue'.tr));

  await waitFor(tester, statusTitle, name: '${config.runId}-${config.provider}-dashboard');
}
