/// Decides when a calendar the server cannot read turns the screen to "status unknown".
///
/// A short outage at Google or Microsoft should not blank the room: for a few minutes the tablet
/// keeps its last known meetings, marked as possibly outdated. After that, or at once when it has
/// never read the calendar, it says the status is unknown rather than guess.
class CalendarOutage {
  static const grace = Duration(minutes: 3);

  bool _hadRead = false;
  DateTime? _since;

  /// The calendar was read: the meetings on screen are real, and any outage is over.
  void succeeded() {
    _hadRead = true;
    _since = null;
  }

  /// The meetings on screen were dropped (the display was paused): there is nothing left to fall
  /// back on, so the next failure says the status is unknown at once.
  void forget() {
    _hadRead = false;
    _since = null;
  }

  /// The calendar could not be read at [now]. True when the screen should say the status is unknown.
  bool failed(DateTime now) {
    _since ??= now;
    return !_hadRead || now.difference(_since!) >= grace;
  }
}
