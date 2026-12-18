import 'package:flutter/material.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:get/get.dart';
import 'package:pinput/pinput.dart';
import 'package:spacepad/pages/login_page.dart';

void main() {
  // pinput 7 is built on the separate material_ui package, so the Scaffold from flutter/material is
  // not a Material ancestor it recognises. Without its own, the code field renders as an error box.
  for (final locale in const [Locale('en'), Locale('nl')]) {
    testWidgets(
        'the connect code field builds without errors in ${locale.languageCode}',
        (tester) async {
      tester.view.physicalSize = const Size(1180, 820);
      tester.view.devicePixelRatio = 1;
      addTearDown(tester.view.reset);

      await tester.pumpWidget(GetMaterialApp(
        locale: locale,
        supportedLocales: const [Locale('en'), Locale('nl')],
        localizationsDelegates: const [
          GlobalMaterialLocalizations.delegate,
          GlobalWidgetsLocalizations.delegate,
          GlobalCupertinoLocalizations.delegate,
        ],
        home: const LoginPage(),
      ));
      await tester.pump();

      expect(tester.takeException(), isNull);
      expect(find.byType(Pinput), findsOneWidget);
    });
  }
}
