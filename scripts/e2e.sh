#!/usr/bin/env bash
# End-to-end release tests: the real app in the iOS simulator against the local stage and two
# real room calendars (Google, Outlook). Run by hand before building a release.
#
#   scripts/e2e.sh [google|outlook|both] [--only 1,2,F3] [--skip F2]
#
# Settings come from the backend env file written by `php artisan e2e:setup` (E2E_ENV_FILE,
# default ../.dev/backend.env next to the main checkout). See scripts/e2e-setup.md.
set -uo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
MAIN="$(git -C "$ROOT" worktree list --porcelain | awk '/^worktree /{print $2; exit}')"
ENV_FILE="${E2E_ENV_FILE:-$MAIN/.dev/backend.env}"
BASE_URL="${E2E_BASE_URL:-http://localhost:8000}"
POLL_SECONDS="${E2E_POLL_SECONDS:-5}"

PROVIDERS=(google outlook)
ONLY=""
SKIP=""
while [[ $# -gt 0 ]]; do
  case "$1" in
    google|outlook) PROVIDERS=("$1") ;;
    both) PROVIDERS=(google outlook) ;;
    --only) ONLY="$2"; shift ;;
    --skip) SKIP="$2"; shift ;;
    -h|--help) sed -n '2,9p' "$0"; exit 0 ;;
    *) echo "Unknown argument: $1" >&2; exit 2 ;;
  esac
  shift
done

die() { echo "✗ $*" >&2; exit 1; }
ok() { echo "✓ $*"; }

# The tablet shows today's meetings only and the flows plan up to two hours ahead; a run of both
# providers takes about half an hour. Later in the evening flows 2 and 5 fail on the date line.
hour="$(date +%-H)"
(( hour >= 1 && hour < 21 )) || [[ -n "${E2E_ANY_TIME:-}" ]] \
  || die "Run between 01:00 and 21:00 local time: the flows book up to two hours ahead and the tablet shows only today."

[[ -f "$ENV_FILE" ]] || die "No env file at $ENV_FILE. Run php artisan e2e:setup first (scripts/e2e-setup.md)."
env_value() { grep -E "^$1=" "$ENV_FILE" | tail -1 | cut -d= -f2-; }
SECRET="$(env_value E2E_SECRET)"
GOOGLE_DISPLAY="$(env_value E2E_GOOGLE_DISPLAY)"
OUTLOOK_DISPLAY="$(env_value E2E_OUTLOOK_DISPLAY)"
[[ -n "$SECRET" && -n "$GOOGLE_DISPLAY" && -n "$OUTLOOK_DISPLAY" ]] || die "E2E keys missing in $ENV_FILE. Run php artisan e2e:setup."

RUN_ID="$(date +%Y%m%d%H%M%S)"
REPORT_DIR="${E2E_REPORT_DIR:-$(dirname "$ENV_FILE")/e2e-reports}/$RUN_ID"
mkdir -p "$REPORT_DIR"
RESULTS="$REPORT_DIR/results.txt"
: > "$RESULTS"

# fixture METHOD PATH [JSON] -> body on stdout, fails on a non-2xx answer
fixture() {
  local out code
  out="$(curl -sS -m 60 -X "$1" "$BASE_URL$2" -H "X-E2E-Secret: $SECRET" -H 'Accept: application/json' \
    -H 'Content-Type: application/json' ${3:+-d "$3"} -w $'\n%{http_code}')" || return 1
  code="${out##*$'\n'}"
  printf '%s' "${out%$'\n'*}"
  [[ "$code" =~ ^2 ]]
}

display_for() { [[ "$1" == google ]] && echo "$GOOGLE_DISPLAY" || echo "$OUTLOOK_DISPLAY"; }
name_for() { [[ "$1" == google ]] && echo "E2E Google" || echo "E2E Outlook"; }

CLEANED=0
cleanup() {
  [[ $CLEANED == 1 ]] && return
  CLEANED=1
  echo "… cleaning up"
  if summary="$(fixture POST /e2e/cleanup)"; then
    echo "$summary" > "$REPORT_DIR/cleanup.json"
    ok "cleanup: $summary"
  else
    echo "✗ cleanup failed: $summary. Run: curl -X POST $BASE_URL/e2e/cleanup -H 'X-E2E-Secret: …'" >&2
  fi
}
trap cleanup EXIT
trap 'exit 130' INT TERM

echo "End-to-end run $RUN_ID → $REPORT_DIR"

# --- Preflight ---------------------------------------------------------------------------------
fixture GET /e2e/ping >/dev/null \
  || die "The stage on $BASE_URL does not answer the fixture. Is it running this branch (dev use <worktree>), locally, with E2E_SECRET in $ENV_FILE?"
ok "stage answers the fixture"

if command -v dev >/dev/null; then
  live="$(dev status 2>/dev/null | sed -n 's/.*worktree *//p' | head -1)"
  branch="$(git -C "$ROOT" rev-parse --abbrev-ref HEAD)"
  [[ "$live" == *"[$branch]"* ]] || die "The stage runs $live, not this branch ($branch). Switch it with dev use first."
  ok "stage runs $branch"
fi

fixture POST /e2e/cleanup >/dev/null || die "The opening cleanup failed."
ok "leftovers from earlier runs cleared"

for p in "${PROVIDERS[@]}"; do
  d="$(display_for "$p")"
  status="$(fixture GET "/e2e/displays/$d/account-status")" || die "$(name_for "$p"): account status unavailable."
  [[ "$status" == *'"connected"'* ]] || die "$(name_for "$p"): the calendar account needs reconnecting in the portal ($status)."
  start="$(date -u -v+3H +%Y-%m-%dT%H:%M:00Z)"; end="$(date -u -v+3H -v+15M +%Y-%m-%dT%H:%M:00Z)"
  probe="$(fixture POST "/e2e/displays/$d/provider-events" "{\"title\":\"E2E-probe\",\"start\":\"$start\",\"end\":\"$end\"}")" \
    || die "$(name_for "$p"): cannot write to the calendar ($probe). The account needs write access."
  fixture DELETE "/e2e/displays/$d/provider-events?title=E2E-probe" >/dev/null || die "$(name_for "$p"): cannot delete the probe meeting."
  room="$(fixture GET "/e2e/displays/$d/room-status")" || die "$(name_for "$p"): room status unavailable."
  [[ "$room" == *'"busyNow":false'* ]] || die "$(name_for "$p"): the room is in use by a real meeting in the coming hour ($room). Try later."
  ok "$(name_for "$p"): account connected, calendar writable, room free"
done

UDID="$(xcrun simctl list devices booted | sed -n 's/.*(\([0-9A-F-]\{36\}\)) (Booted).*/\1/p' | head -1)"
[[ -n "$UDID" ]] || die "No booted simulator. Boot an iPad simulator first."
ok "simulator $UDID"

[[ ",$SKIP," == *",F2,"* ]] || echo "! F2 puts the stage on $BASE_URL in maintenance for about a minute, at the end of each provider."

# --- Run ---------------------------------------------------------------------------------------
cd "$ROOT/app" || die "No app directory."
for p in "${PROVIDERS[@]}"; do
  defines="$REPORT_DIR/defines-$p.json"
  cat > "$defines" <<JSON
{"E2E_BASE_URL":"$BASE_URL","E2E_SECRET":"$SECRET","E2E_DISPLAY_ID":"$(display_for "$p")","E2E_DISPLAY_NAME":"$(name_for "$p")",
 "E2E_PROVIDER":"$p","E2E_RUN_ID":"$RUN_ID","E2E_POLL_SECONDS":"$POLL_SECONDS","E2E_ONLY":"$ONLY","E2E_SKIP":"$SKIP"}
JSON
  echo "… $p: running the app"
  E2E_SCREENSHOT_DIR="$REPORT_DIR/screenshots" fvm flutter drive \
    --driver=test_driver/e2e_driver.dart --target=integration_test/e2e/e2e_test.dart \
    -d "$UDID" --dart-define-from-file="$defines" > "$REPORT_DIR/$p.log" 2>&1
  rm -f "$defines"
  # A failed build can leave an older app on the simulator that then runs: never report that.
  if grep -q "Could not build the application\|Failed to build" "$REPORT_DIR/$p.log"; then
    echo "E2E-RESULT fail $p build 0 the app did not build, see $p.log" >> "$RESULTS"
    continue
  fi
  grep -o 'E2E-RESULT .*' "$REPORT_DIR/$p.log" >> "$RESULTS"
  grep -o 'E2E-OBSERVED .*' "$REPORT_DIR/$p.log" >> "$REPORT_DIR/observed.txt" 2>/dev/null
  grep -q "E2E-RESULT" "$REPORT_DIR/$p.log" || echo "E2E-RESULT fail $p run 0 the app did not start, see $p.log" >> "$RESULTS"
done

cleanup

# --- Report ------------------------------------------------------------------------------------
{
  echo "# End-to-end run $RUN_ID"
  echo
  echo "| Provider | Flow | Result | Seconds | Detail |"
  echo "|---|---|---|---|---|"
  while read -r _ verdict provider flow secs detail; do
    echo "| $provider | $flow | $verdict | $secs | ${detail//|//} |"
  done < "$RESULTS"
  if [[ -s "$REPORT_DIR/observed.txt" ]]; then
    echo; echo "## Observed"; echo; sed 's/^E2E-OBSERVED /- /' "$REPORT_DIR/observed.txt"
  fi
  if [[ -d "$REPORT_DIR/screenshots" ]]; then
    echo; echo "## Screenshots"; echo
    for f in "$REPORT_DIR"/screenshots/*.png; do echo "- [$(basename "$f")](screenshots/$(basename "$f"))"; done
  fi
} > "$REPORT_DIR/report.md"

pass="$(grep -c '^E2E-RESULT pass' "$RESULTS")"; fail="$(grep -c '^E2E-RESULT fail' "$RESULTS")"; skip="$(grep -c '^E2E-RESULT skip' "$RESULTS")"
echo
cat "$REPORT_DIR/report.md"
echo
echo "$pass passed, $fail failed, $skip skipped. Report: $REPORT_DIR/report.md"
[[ "$fail" == 0 ]]
