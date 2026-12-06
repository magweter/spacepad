import 'dart:io';

import 'package:integration_test/integration_test_driver_extended.dart';

/// Host side of the end-to-end suite (scripts/e2e.sh): saves the screenshots the tests take on a
/// failure into E2E_SCREENSHOT_DIR.
Future<void> main() async {
  final dir = Platform.environment['E2E_SCREENSHOT_DIR'] ?? 'build/e2e-screenshots';
  await integrationDriver(
    onScreenshot: (String name, List<int> bytes, [Map<String, Object?>? args]) async {
      final file = File('$dir/$name.png');
      await file.create(recursive: true);
      await file.writeAsBytes(bytes);
      return true;
    },
  );
}
