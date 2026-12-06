import 'package:flutter_test/flutter_test.dart';
import 'package:integration_test/integration_test.dart';

import 'flows/booking_flows.dart';
import 'flows/failure_flows.dart';
import 'flows/provider_flows.dart';
import 'support/app_driver.dart';

/// The end-to-end release suite for one provider. Run it through scripts/e2e.sh (`dev e2e`),
/// which passes the settings, collects the E2E-RESULT lines and always cleans up.
void main() {
  IntegrationTestWidgetsFlutterBinding.ensureInitialized();
  // A tap that lands on nothing fails the flow at once instead of timing out later.
  WidgetController.hitTestWarningShouldBeFatal = true;

  testWidgets('end to end: ${config.provider}', (tester) async {
    final run = FlowRun(tester);
    await fixture.setSettings(booking: true, checkIn: false, extend: true, showTitle: true, showOrganizer: true, theme: 'classic', allDayBlocking: false);
    try {
      await run.flow('pair', () => launchAndPair(tester));
      if (run.failures.isEmpty) {
        await providerFlows(run, tester);
        await bookingFlows(run, tester);
        await failureFlows(run, tester);
      }
    } finally {
      await fixture.restoreSettings();
    }
    run.finish();
  }, timeout: const Timeout(Duration(minutes: 40)));
}
