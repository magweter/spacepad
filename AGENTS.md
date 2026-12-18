# AGENTS.md

Instructions for AI coding agents working in this repository. See `CLAUDE.md` for the
architecture overview, conventions and per-area guidelines. This file covers **how to
actually run the project locally**, which is not obvious from the toolchain defaults on
this machine.

## Running the backend (Laravel)

Run from `backend/`. The primary command:

```bash
npx concurrently -c "#93c5fd,#c4b5fd,#fb7185,#fdba74" "php84 artisan serve" "php84 artisan queue:listen --tries=1" "php84 artisan pail --timeout=0" "pnpm run dev" --names=server,queue,logs,vite
```

This starts four processes: the web server on `http://127.0.0.1:8000`, the queue worker,
the Pail log tail, and Vite on `http://localhost:5173`.

If that fails, fall back to the Composer script (same four processes, via `php` and `npm`):

```bash
composer dev
```

Notes:

- **Use `php84`, never plain `php`.** `php84` is Herd's PHP 8.4 binary
  (`~/Library/Application Support/Herd/bin/php84`). The default `php` on this machine is
  8.2 and the backend requires 8.4+, so it fails. When running `composer dev` (which calls
  a bare `php` internally), prefix the PATH instead:
  `PATH="/opt/homebrew/opt/php@8.4/bin:$PATH" composer dev`.
- **`pnpm` needs Node >= 22.13.** The default `node` here is Herd's v18.17.0, which makes
  `pnpm` abort before it starts. Put Homebrew's Node (v23) first in PATH for the
  concurrently command: `PATH="/opt/homebrew/bin:$PATH" npx concurrently ...`. The
  `composer dev` fallback uses `npm`, which works on Node 18.
- **The live database is `backend/storage/database.sqlite`** (SQLite, already migrated).
  `backend/database/database.sqlite` is a leftover 0-byte file. Do not delete or migrate
  either without asking; `php84 artisan db:show` tells you which one is active.

Server binds to `127.0.0.1` only, so `curl http://localhost:8000` can fail where
`curl http://127.0.0.1:8000` succeeds.

## Running the Flutter app

Run from `app/`. **Always go through `fvm`:**

```bash
fvm flutter run -d <device-id>
```

List devices with `fvm flutter devices`. An iPad simulator is the closest match to a real
room display; `macos` and `chrome` also work for quick checks.

Notes:

- **Do not use the `flutter` on PATH.** It is `/Users/Shared/flutter` on the master
  channel (3.29.0-pre, Dart 3.7.0-dev) and `pub get` fails there: `google_fonts ^8.2.1`
  requires Dart `^3.10.0`. The project pins Flutter **3.44.8** via `app/.fvm`, which
  resolves fine.
- `app/.env` has `API_URL=https://app.spacepad.io` (production). Leave it alone. To point
  the app at the local backend, pick the **self hosted** option inside the app and enter
  `http://localhost:8000`. Confirm it took effect by watching the app log for
  `GET: http://localhost:8000/api/devices/me`.
- The iOS build warns that all plugins are Swift Packages while `ios/` still has CocoaPods
  integration. Harmless, only a build-time cost. Do not deintegrate without asking.
- **Previewing a panel resolution.** Room display panels are often 1024x600, which is not an iOS
  device size. Pass `--dart-define=FORCE_SIZE=1024x600` and the app lays itself out at exactly
  those logical pixels inside a letterboxed canvas, on any device:

  ```bash
  fvm flutter run -d <device-id> --dart-define=FORCE_SIZE=1024x600
  ```

  It is read in `app/lib/main.dart` and applied through the `GetMaterialApp` builder, so every
  `MediaQuery`-driven layout decision (including `_isPhone`) sees the forced size. Omit the flag
  and nothing changes. A dart-define only takes effect on a full run, not on hot reload.
- Hot reload (`r` / `R`) needs an interactive TTY. If you start `flutter run` as a
  background process, you cannot hot reload it; tell the user to run it in their own
  terminal when they want that.

## Demo setup for testing

To test on the tablet without logging in, pairing or booking meetings, run from `backend/`:

```bash
php84 artisan spacepad:demo
```

It creates (or reuses) the account `demo@spacepad.test` with Pro, a display "Boardroom Lighthouse"
on an internal calendar, a tablet already paired to it, and meetings around the current time: one
running now with a long subject, a few after it. It prints a portal login link (15 minutes, one
use) and a complete `fvm flutter run --dart-define=DEMO_...` command; append `-d <device-id>` and
any other flags. The app then opens straight on the dashboard of that display.

- Run it again to move the meetings to the current time and get a fresh link. Each run replaces
  the tablet's token, so only the latest printed command works.
- The URL in the command is `APP_URL`. Pass `--url=` when the backend runs elsewhere, for example
  `--url=http://10.0.2.2:8000` for an Android emulator.
- It refuses to run when `APP_ENV=production`.

## LED test build (Philips SICP, Qbic)

The live integration lives in `app/lib/services/led_service.dart` and is switched on per display with the
"Device LED strips" setting (`led_enabled`, Display section). The hardware is reached through
a driver in `app/lib/services/led/`: Qbic panels (picked by Android manufacturer, brand or a TD-xxxx model name) use their
local API on `localhost:8080` with the `led_password` setting (default `12345678`); everything else uses the
same SICP service as the test page below. The Qbic API itself is `app/lib/services/qbic_service.dart`,
shared with the test page. All share the colours in `app/lib/models/led_color.dart`.

A temporary test page for the LED strips on Philips displays and Qbic panels (spec:
`.claude/specs/led-test-spec.md`). It only exists when built with `--dart-define=LED_TEST=true`;
all references sit behind the `const` flag in `app/lib/build_flags.dart`, so a normal build
tree-shakes it out. The entry is a "LED test" button on the display picker (`DisplayPage`). The page
starts on Qbic when the device reports itself as Qbic, else on Philips; the customer can switch.

- Build the APK for the customer: `tools/build_led_test.sh` (also passes `APP_VERSION`).
- Test without hardware: `python3 tools/fake_sicp_server.py` (port 5000, `--mode nack|nav|silent`
  for failure cases), then on an Android emulator `adb reverse tcp:5000 tcp:5000` and
  `fvm flutter run -d <emulator> --dart-define=LED_TEST=true`.
- Qbic panels without hardware: `python3 tools/fake_qbic_server.py` (port 8080, factory password,
  `--password`, `--token-ttl` to test token renewal, `--mode error|slow|noleds|badjson` for failure
  cases). It prints every colour it receives. The live driver is only picked on a device that reports
  itself as Qbic; the test page can be switched to Qbic by hand (`adb reverse tcp:8080 tcp:8080`).
