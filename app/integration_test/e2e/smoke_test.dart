import 'package:flutter_test/flutter_test.dart';
import 'package:integration_test/integration_test.dart';

import 'support/app_driver.dart';

/// Pairs the app through the login screen and shows the dashboard: the quickest check that the
/// stage, the fixture and the simulator are wired up.
void main() {
  IntegrationTestWidgetsFlutterBinding.ensureInitialized();

  testWidgets('smoke', (tester) async {
    final run = FlowRun(tester);
    await run.flow('smoke', () async {
      await launchAndPair(tester);
      expect(statusTitle, findsOneWidget);
    });
    run.finish();
  }, timeout: const Timeout(Duration(minutes: 5)));
}
