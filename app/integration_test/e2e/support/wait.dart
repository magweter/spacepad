import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:integration_test/integration_test.dart';

/// Pumps until [condition] holds or [timeout] passes. On a timeout it saves a screenshot named
/// [name] (the runner collects them for the report) and fails with every text on screen, so a
/// failure says what the tablet showed instead.
Future<void> waitUntil(
  WidgetTester tester,
  bool Function() condition, {
  required String name,
  required String what,
  Duration timeout = const Duration(seconds: 90),
}) async {
  final deadline = DateTime.now().add(timeout);
  while (DateTime.now().isBefore(deadline)) {
    await tester.pump(const Duration(milliseconds: 500));
    if (condition()) return;
  }
  await failWithScreenshot(tester, name, 'Timed out after ${timeout.inSeconds}s waiting for: $what');
}

Future<void> waitFor(WidgetTester tester, Finder finder, {required String name, Duration timeout = const Duration(seconds: 90)}) =>
    waitUntil(tester, () => finder.evaluate().isNotEmpty, name: name, what: finder.describeMatch(Plurality.one), timeout: timeout);

Future<void> waitForGone(WidgetTester tester, Finder finder, {required String name, Duration timeout = const Duration(seconds: 90)}) =>
    waitUntil(tester, () => finder.evaluate().isEmpty, name: name, what: 'gone: ${finder.describeMatch(Plurality.one)}', timeout: timeout);

/// Polls an async check (a fixture call) until it holds, pumping the app in between.
Future<void> eventually(WidgetTester tester, Future<bool> Function() check, {required String name, required String what, Duration timeout = const Duration(seconds: 90)}) async {
  final deadline = DateTime.now().add(timeout);
  while (DateTime.now().isBefore(deadline)) {
    if (await check()) return;
    await tester.pump(const Duration(seconds: 3));
  }
  await failWithScreenshot(tester, name, 'Timed out after ${timeout.inSeconds}s waiting for: $what');
}

Future<Never> failWithScreenshot(WidgetTester tester, String name, String message) async {
  final binding = IntegrationTestWidgetsFlutterBinding.instance;
  try {
    // Only needed on Android; iOS can take the screenshot straight away.
    await binding.convertFlutterSurfaceToImage();
    await tester.pump();
  } catch (_) {}
  try {
    await binding.takeScreenshot(name);
  } catch (_) {
    // A screenshot is a bonus; the failure message is what matters.
  }
  fail('$message\nOn screen: ${visibleTexts()}');
}

List<String> visibleTexts() => find.byType(Text).evaluate().map((e) {
      final w = e.widget as Text;
      return w.data ?? w.textSpan?.toPlainText() ?? '';
    }).where((t) => t.trim().isNotEmpty).toList();

/// Finds a Text or RichText whose content contains [part].
Finder textContaining(String part) => find.byWidgetPredicate((w) {
      if (w is Text) return (w.data ?? w.textSpan?.toPlainText() ?? '').contains(part);
      if (w is RichText) return w.text.toPlainText().contains(part);
      return false;
    });

/// Taps [finder] once the screen is still: a page that is scrolling or animating ignores taps.
/// Uses timed pumps, not pumpAndSettle, because the dashboard has a ticking clock.
Future<void> tapSettled(WidgetTester tester, Finder finder) async {
  await tester.pump(const Duration(milliseconds: 600));
  await tester.ensureVisible(finder);
  await tester.pump(const Duration(milliseconds: 600));
  await tester.tap(finder);
  await tester.pump();
}
