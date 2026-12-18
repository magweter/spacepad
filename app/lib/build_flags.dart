/// Compile-time switches, set with `--dart-define`.
///
/// Every flag here is a `const`, so code guarded by `if (flag)` is removed from builds where
/// the flag is off. Keep it that way: a non-const read would keep the guarded code in the binary.
library;

/// The LED test page for Philips SICP displays and Qbic panels, only in a test build:
/// `--dart-define=LED_TEST=true`. A normal build contains no trace of it.
const bool ledTestEnabled = bool.fromEnvironment('LED_TEST');

/// App version shown on the LED test page, passed by `tools/build_led_test.sh`.
const String appVersionDefine = String.fromEnvironment('APP_VERSION');

/// Demo mode for local testing, filled in by `php artisan spacepad:demo`, which prints the whole
/// `flutter run` command. With all three set the app skips pairing and choosing a display and
/// opens the dashboard of the demo display. Without them nothing changes.
const String demoApiUrl = String.fromEnvironment('DEMO_API_URL');
const String demoToken = String.fromEnvironment('DEMO_TOKEN');
const String demoDisplayId = String.fromEnvironment('DEMO_DISPLAY_ID');
const bool demoMode = demoApiUrl != '' && demoToken != '' && demoDisplayId != '';

/// Poll interval in seconds for the end-to-end release tests (`scripts/e2e.sh`), which would
/// otherwise wait a minute or more for every change to reach the screen. 0, the default, keeps
/// the normal 55 to 65 second cadence and backoff.
const int e2ePollSeconds = int.fromEnvironment('E2E_POLL_SECONDS');
