import 'dart:math';

import 'package:spacepad/build_flags.dart';

const int _pollMinSeconds = 55;
const int _pollJitterSeconds = 10;
const int _pollBackoffCapSeconds = 600;

/// The wait before the next data refresh, after [failures] failed fetches in a row.
///
/// Normally a fresh random offset in 55 to 65 seconds, because a fleet that all lost the server
/// at the same moment otherwise comes back in lockstep. After failures it doubles per failure
/// (60s, 120s, 240s, ...) up to 600 seconds, drawn from the [half, full] range so retries spread
/// out too. With [pollSeconds] set (end-to-end tests only) the wait is exactly that, and at most
/// twice that after failures.
Duration nextPollDelay({required int failures, required Random random, int pollSeconds = e2ePollSeconds}) {
  if (pollSeconds > 0) {
    return Duration(seconds: failures == 0 ? pollSeconds : pollSeconds * 2);
  }

  if (failures == 0) {
    return Duration(seconds: _pollMinSeconds + random.nextInt(_pollJitterSeconds + 1));
  }

  final int ceiling = min(60 * (1 << min(failures - 1, 5)), _pollBackoffCapSeconds);

  return Duration(seconds: ceiling ~/ 2 + random.nextInt(ceiling ~/ 2 + 1));
}
