import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:get/get.dart';
import 'package:spacepad/controllers/display_controller.dart';
import 'package:spacepad/pages/display_page.dart';

class _NoApiDisplayController extends DisplayController {
  @override
  Future<void> getDisplays() async {}
}

void main() {
  // The page used to be one status bar taller than the screen, so opening the display dropdown
  // scrolled it. It should only scroll when its content does not fit.
  testWidgets('the display page does not scroll when its content fits',
      (tester) async {
    tester.view.physicalSize = const Size(1180, 820);
    tester.view.devicePixelRatio = 1;
    tester.view.padding = const FakeViewPadding(top: 24);
    addTearDown(tester.view.reset);
    Get.put<DisplayController>(_NoApiDisplayController());
    addTearDown(Get.reset);

    await tester.pumpWidget(const GetMaterialApp(home: DisplayPage()));
    await tester.pump();

    final scrollables =
        tester.stateList<ScrollableState>(find.byType(Scrollable));
    for (final s in scrollables) {
      expect(s.position.maxScrollExtent, 0,
          reason: 'nothing to scroll on a page that fits');
    }
  });

  testWidgets('the display page scrolls when its content does not fit',
      (tester) async {
    tester.view.physicalSize = const Size(600, 300);
    tester.view.devicePixelRatio = 1;
    addTearDown(tester.view.reset);
    Get.put<DisplayController>(_NoApiDisplayController());
    addTearDown(Get.reset);

    await tester.pumpWidget(const GetMaterialApp(home: DisplayPage()));
    await tester.pump();

    expect(tester.takeException(), isNull, reason: 'no overflow');
    expect(
        tester
            .state<ScrollableState>(find.byType(Scrollable).first)
            .position
            .maxScrollExtent,
        greaterThan(0));
  });
}
