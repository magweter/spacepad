import 'package:spacepad/exceptions/api_exception.dart';

/// Why the tablet shows no room status: the display is paused (by hand, or because the free plan
/// keeps one display on), or the server cannot read the room's calendar.
enum DisplayBlock {
  paused,

  /// The server could not read the calendar (an expired token, an outage). Not set straight from
  /// the answer: see [CalendarOutage] for when the screen switches.
  calendarUnavailable;

  /// Whether the error is the server saying it cannot read this display's calendar.
  static bool isCalendarUnavailable(Object error) =>
      error is ApiException && error.errorCode == 'calendar_unavailable';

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
