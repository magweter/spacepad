# End-to-end release tests: setup

`scripts/e2e.sh` runs the real tablet app in the iOS simulator against the local stage and two
real room calendars, one in Google Workspace and one in Microsoft 365. It is run by hand before a
release build. These steps are done once per machine.

## What you need

- The local stage (`dev`) on `http://localhost:8000`, running the branch under test.
- In the portal of that stage: a Google account and a Microsoft account connected **with write
  access**, each able to see one room (a Google resource calendar, a Microsoft room mailbox). The
  workspace that owns each account needs Pro.
- A booted iPad simulator, and `fvm` with the Flutter version from `app/.fvm`.

## Once

1. Find the `calendars` row id of each room (the room as connected through its account).
2. From `backend/`, write the displays and the fixture settings into the stage's env file:

   ```bash
   php artisan e2e:setup --google-calendar=<row id> --outlook-calendar=<row id> --env-file=<path to the stage's backend .env>
   ```

   This creates the displays **E2E Google** and **E2E Outlook** on those rooms (or reuses them),
   and adds `E2E_SECRET`, `E2E_DISPLAYS`, `E2E_GOOGLE_DISPLAY`, `E2E_OUTLOOK_DISPLAY` and
   `E2E_TOKEN_BACKUP` to the env file. Run it again any time; it keeps the secret.

The fixture routes (`/e2e/*`) only exist when the app runs with `APP_ENV=local` and `E2E_SECRET`
set. Never set `E2E_SECRET` anywhere else.

## Each run

```bash
scripts/e2e.sh              # both providers
scripts/e2e.sh google       # one provider
scripts/e2e.sh --only 1,2,3 # some flows
scripts/e2e.sh --skip F2    # leave out the flow that puts the stage in maintenance
```

The runner checks the stage, the accounts, write access and that the rooms are free, then runs
the flows and always cleans up (E2E meetings, bookings made on the E2E displays, settings, pause
state, the broken token of flow F1, maintenance mode), also after a failure or Ctrl-C. The report
and failure screenshots go to `e2e-reports/<run id>/` next to the env file.

When a run was killed hard (the machine slept, the terminal closed), the next run repairs what it
left behind before it starts.
