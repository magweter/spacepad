import 'dart:math';

import 'package:flutter_test/flutter_test.dart';
import 'package:spacepad/poll_delay.dart';

void main() {
  test('default delay stays between 55 and 65 seconds', () {
    final random = Random(1);
    for (var i = 0; i < 1000; i++) {
      final d = nextPollDelay(failures: 0, random: random, pollSeconds: 0).inSeconds;
      expect(d, inInclusiveRange(55, 65));
    }
  });

  test('default backoff never exceeds 600 seconds', () {
    final random = Random(2);
    for (var failures = 1; failures < 12; failures++) {
      for (var i = 0; i < 200; i++) {
        final d = nextPollDelay(failures: failures, random: random, pollSeconds: 0).inSeconds;
        expect(d, lessThanOrEqualTo(600));
        expect(d, greaterThanOrEqualTo(30));
      }
    }
  });

  test('E2E delay is exact with no failures', () {
    expect(nextPollDelay(failures: 0, random: Random(3), pollSeconds: 5), const Duration(seconds: 5));
  });

  test('E2E backoff is capped at twice the delay', () {
    final random = Random(4);
    for (var failures = 1; failures < 12; failures++) {
      final d = nextPollDelay(failures: failures, random: random, pollSeconds: 5).inSeconds;
      expect(d, inInclusiveRange(5, 10));
    }
  });
}
