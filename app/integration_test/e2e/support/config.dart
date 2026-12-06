/// Run settings for the end-to-end suite, passed by scripts/e2e.sh with --dart-define-from-file.
/// Nothing here has a useful default: without the runner the suite refuses to start.
class E2EConfig {
  final String baseUrl;
  final String secret;
  final String displayId;
  final String displayName;
  final String provider;
  final String runId;

  const E2EConfig({
    required this.baseUrl,
    required this.secret,
    required this.displayId,
    required this.displayName,
    required this.provider,
    required this.runId,
  });

  factory E2EConfig.fromEnvironment() {
    const config = E2EConfig(
      baseUrl: String.fromEnvironment('E2E_BASE_URL'),
      secret: String.fromEnvironment('E2E_SECRET'),
      displayId: String.fromEnvironment('E2E_DISPLAY_ID'),
      displayName: String.fromEnvironment('E2E_DISPLAY_NAME'),
      provider: String.fromEnvironment('E2E_PROVIDER'),
      runId: String.fromEnvironment('E2E_RUN_ID'),
    );
    if ([config.baseUrl, config.secret, config.displayId, config.displayName, config.runId].any((v) => v.isEmpty)) {
      throw StateError('Run the end-to-end suite through scripts/e2e.sh (dev e2e), which passes its settings.');
    }
    return config;
  }

  /// The meeting title for a flow, unique per run: `E2E-<runId>-<flow>`.
  String title(String flow) => 'E2E-$runId-$flow';
}
