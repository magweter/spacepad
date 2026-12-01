import 'package:spacepad/exceptions/api_exception.dart';

/// Why the server will not give this tablet its room data, when the display itself is the reason:
/// it is paused, by hand or because the free plan keeps one display on.
enum DisplayBlock {
  paused;

  /// The block the error stands for, or null for any other error.
  ///
  /// Servers send a stable `error_code` with these. Servers from before that only send the
  /// message, so those are matched too, as is the old "needs Pro" answer.
  static DisplayBlock? fromError(Object error) {
    if (error is! ApiException || error.code != 400) return null;

    if (error.errorCode == 'display_paused' || error.errorCode == 'display_requires_pro') {
      return DisplayBlock.paused;
    }

    final message = error.message ?? '';
    if (message == 'Display is deactivated' || message.startsWith('This display needs Pro')) {
      return DisplayBlock.paused;
    }

    return null;
  }
}
