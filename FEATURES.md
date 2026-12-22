# Spacepad — Feature Overview

A privacy-focused room display app that shows real-time room availability, synced with your existing calendar.

---

## Calendar Integrations

- **Microsoft 365 / Exchange Online** — connect via OAuth with admin consent; read-only or read/write.
  Personal Microsoft accounts (Outlook.com, Hotmail) connect too and show their own calendars: they
  sign in once more with Calendars.Read(Write), as Microsoft gives them none of the work scopes
  A room missing from Microsoft's room list (most often one hidden from the address book, which
  Microsoft leaves out of Places) can be looked up by its email address when creating a display.
  Spacepad reads its calendar the way the display will, so a typo or missing access shows at once
  Rooms added this way stay in the room list afterwards, marked "Added by email"
- **Google** — Workspace via OAuth or service account with domain-wide delegation; read-only or read/write.
  A personal Google account connects too and shows its own calendars (no rooms)
- **CalDAV** — generic CalDAV support for self-hosted and third-party calendar servers. Connect
  using the CalDAV server address or a room's CalDAV principal URL to discover its calendars.
- Real-time sync with webhook-based push updates
- The calendar's own free/busy flag decides what blocks the room: events marked "free" (Outlook "Show as: Free", Google "Show as available", CalDAV `TRANSP:TRANSPARENT`) never do
- All-day events block the room for the whole day, from midnight to midnight on the tablet's own clock, including multi-day events. Can be turned off per display
- Manual refresh available from the tablet at any time

---

## Tablet Display

### Room Status
- Color-coded status at a glance: **green** (available), **red** (reserved), **amber** (transitioning / check-in required)
- Fully customizable state labels per display (e.g. "All yours!", "Keep it short!", "In a meeting")
- Current meeting title (can be hidden for privacy)
- Meeting organizer name (optional, per display)
- Time remaining in current meeting ("Till end of day" for an all-day event, "Until <date>" when it runs for several days)
- Time until next meeting
- Next upcoming event preview
- LED strips on Philips signage displays (Network SICP) and Qbic panels (TD-1050, TD-1060, TD-1070) follow the same colours: green, orange and red, white on the room picker. Optional per display, off by default

### Clock & Identity
- Real-time digital clock
- Room name displayed prominently. The corner also responds to a long press, so hidden admin
  actions stay reachable.
- Custom logo support

### Booking
- Book the room directly from the tablet
- Duration options: 15, 30, or 60 minutes, plus a custom duration picker
- Future bookings: optionally allow booking rooms for other days
- Bookings sync back to the connected calendar (requires write permission)
- Unavailable time slots shown as disabled

### Extend Meeting
- Extend an active meeting by +15, +30, or +60 minutes directly from the tablet
- Not offered for all-day events, which already run to the end of the day
- Syncs the change back to the external calendar

### End Meeting
- End the current meeting early from the tablet
- Configurable cancel permissions: everyone, tablet-booked meetings only, or nobody

### Check-In
- Require attendees to check in before a meeting starts
- Configurable check-in window (1–60 minutes before start)
- Configurable grace period (1–30 minutes after start) before the room is released
- Tablet-booked meetings are exempt from check-in automatically
- All-day events never require a check-in and are never released

### Schedule Display
Four modes to show today's schedule — one per display:
- **Disabled** — no schedule shown
- **Side panel** — slides in from the side when a button is tapped
- **Inline** — always-visible timeline embedded within the display, vertically centered alongside the content
- **Full-height panel** — always-visible timeline spanning the full height of the right side of the display
- **View schedule button** — opens a full-day modal overlay (can be combined with any of the above)

The schedule view shows all events for today, tomorrow, and yesterday.

The full-day modal gives each meeting a card: the time and, when **Show organizer** is enabled, the
organizer beside it on the first line, the title underneath. The location comes from the calendar
event and is off by default, because a display hangs beside the room it names and inside the
building it names. Google and Microsoft write the booked room and the address the organiser typed
onto that same location field, so the line covers both and is shown or hidden as a whole.

The "Show meeting title", "Show organizer" and "Show meeting location" settings apply to every
day shown, not just today.

### Advertisement Display
- Show a custom image advertisement on the right half of the screen
- Configurable interval (how often it appears) and duration (how long it stays)
- Dismissed with a tap; disappears automatically after the configured duration

### Stale Data & Connectivity Indicators
- Stale data warning when the display hasn't synced recently
- Distinction between **no internet** and **server unreachable**
- Tap the indicator to manually trigger a refresh — this also resets the retry schedule
- While the server stays unreachable the tablet retries with increasing delays (up to 10 minutes) instead of every minute, so a whole building of tablets does not hammer a recovering server

### Paused Displays
- A paused display (paused by hand, or by the free plan) shows a grey screen with the title "This display
  is paused" that asks to have an admin open the Spacepad management portal, instead of the last known
  meetings. Booking and the LED strips are off; the admin actions stay in the header
- The server answers with `error_code: display_paused` and the room name, so the app tells it apart
  from other errors; older servers are recognised by their message
- The tablet keeps checking at the normal pace and shows the room again within a minute or two of
  being resumed or upgraded

### Calendar Unavailable (Status Unknown)
- When the server cannot read a display's calendar (an expired or revoked token, missing permissions,
  a provider outage), it never serves that as an empty, free-looking day and never caches it. The
  tablet API answers 503 with `error_code: calendar_unavailable` and the room name
- The tablet keeps its last known meetings for three minutes, with the amber "Calendar unavailable" label
  (other failures keep "Sync interrupted", "No internet connection" or "Could not reach server"),
  so a short outage does not blank the room. After that, or at once when it has nothing read before,
  it shows a grey screen titled "Status unknown", at the size of a normal room status, that asks to have an admin check the
  calendar connection in the portal. No meetings, no booking, LED strips neutral, admin actions in the
  header. The paused screen uses the same title size; it recovers on its own at the normal polling pace
- Older app versions treat the answer as any failed fetch: last known meetings plus the "Possibly
  outdated" indicator (named "Sync interrupted" in newer versions), and polling backs off as for any failure. An older app that starts without
  having read the calendar shows an empty day with that indicator
- A failed read is remembered for 50 seconds, so a tablet, a board and the cache warmer asking in the
  same minute make one provider call. Reconnecting the account clears it, so a refresh right after
  reconnecting reads the calendar again. A tablet booking during an outage is refused with the same
  code; the portal says the calendar could not be read
- Boards show such a room in grey as "Unknown"; the portal marks it as a calendar that could not be read

### App Version
- The app sends its version (`X-App-Version`, as in pubspec: 1.6.6+22) with every request; the device
  stores it when it changes
- The portal shows each tablet's app version in the display details, with a
  note when a newer version is out (`TABLET_APP_LATEST_VERSION`, or else the newest version any tablet
  on the instance reported)
- Admins see a Tablet apps tab: tablets per version, share, active in the last 7 days, workspaces and
  last seen, with older apps that do not report a version counted as "Not reported"

---

## Display Settings (Pro)

Managed from the web portal on one **Configure display** screen, grouped into sections (Behavior,
Display, State texts, Branding, Advertisement). Each section either follows the display's linked
profile or holds its own values — see [Display Profiles](#display-profiles-pro).

### The two names

Every display carries two names, both changed in the **Edit details** window (from the display's
"more" menu, its Details panel, or the Details card at the top of Customize, which only shows
them). Customize holds no field that Edit details has, so every setting has one place:

| Name | Where it is used |
|---|---|
| **Display name** | Dashboard only, to tell displays apart. Listed by the tablet's setup wizard and under **Used by** on a profile, so it should be unique per display. |
| **Room name** | Printed in the top right corner of the tablet. Several displays may share it on purpose — a building or floor name, for instance. |

The same window holds an optional **location** (up to 64 characters, e.g. "Floor 1") and **seat count**
(1 to 999). The tablet prints them in small text under the room name as one line, "Floor 1, 12 seats",
or whichever of the two is set; with neither, the room name stands alone. Emptying a field clears it.

For a display on a **Google Workspace** or **Microsoft 365** room, both come from the directory:
the floor (a number becomes "Floor 2", a Google floor section is added after a comma) and the
capacity. A new display gets them from the room list the room picker fetched, without a second
call. In Edit details, empty fields are filled in from the room and marked "Filled in from
your calendar", and stored only on Save. The room list is kept for an hour per calendar account.
A value someone typed is never replaced. CalDAV and personal calendars have no such data.

Neither the names nor these two are inherited from a profile: they belong to the display itself.

| Setting | Options |
|---|---|
| Check-in | On/off, window (minutes), grace period (minutes) |
| Booking | On/off |
| Future bookings | On/off |
| Schedule display | Disabled / Side panel / Inline / View schedule button |
| Extend meeting | On/off |
| Cancel permission | Everyone / Tablet bookings only / Nobody |
| Show organizer | On/off |
| Show meeting title | On/off |
| Show meeting location | On/off (default off) |
| All-day events block the room | On/off (default on) |
| Device LED strips | On/off (default off), Philips SICP displays and Qbic panels |
| Qbic panel password | Optional, Qbic panels only: the admin password of the panel's built-in settings API, which sets the LED colour. Only needed when it was changed from the factory password. Spaces count. An empty display password uses the linked profile's password if set, otherwise the factory default. An empty profile password uses the factory default. |
| Hide admin actions | On/off |
| Border thickness | Small / Medium / Large |

### Admin Action Lockdown
- Optionally hide the switch-room and logout buttons from the tablet UI
- When hidden, admins can still access them by long-pressing the room name, they appear for 30 seconds then auto-hide.
- Full kiosk lockdown via Android Screen Pinning, Android Lock Task Mode (MDM), or iOS Guided Access

---

## Display Customization (Pro)

Part of the same **Configure display** screen, in the Branding, State texts and Advertisement sections.

### Branding
- Choose a **theme** for the whole screen. Also settable on a profile.
  - **Classic** (default): the screen framed in the status colour on black.
  - **Glass**: a dark navy screen with a soft glow in the status colour from the corners, a thick
    status border, frosted translucent buttons, chips, bottom bar and timeline (the schedule and booking popups too,
    on a dark backdrop so the screen behind them does not read through, with the meeting cards in the schedule
    as glass panes instead of solid navy), and the clock and the
    title in a bolder display font (Space Grotesk). Border and glow are green when free, red in use,
    amber when a meeting is about to start or end or check-in is due, and grey while the tablet is
    offline or cannot reach the server; the status always comes with a word on screen. A status change
    crossfades instead of jumping. A background image still works and sits under the glow; the line under the status and
    the line under the room name are set lighter with a soft shadow so they stay readable on a photo (classic keeps them flat grey).
- Upload a custom **logo** (shown on the display)
- Upload a custom **background image** or choose from built-in backgrounds
- Choose a **font family**: Inter, Roboto, Open Sans, Lato, Poppins, Montserrat
- Choose a **text size** (Small / Normal / Large / Extra large) separately for the room name, the
  clock, the meeting title or status, the meeting details under it (time, organizer, time left), the
  buttons (book, check in, extend, end), the bottom toolbar (next meeting and View schedule) and the calendar widget. A size multiplies the scale the display already uses for its screen, so a
  step means the same on a phone as on a large panel. Also settable on a profile.

The meeting title takes at most three lines, and fewer when the space between the header and the
buttons cannot hold three: it shortens with an ellipsis instead of pushing the logo and the
buttons against the header and the bottom bar, which always keep a margin to the content.

### State Text
- Customize the label shown in each room state:
  - Available
  - Transitioning (meeting starting soon)
  - Reserved
  - Check-in required

### Advertisement
- Upload a custom advertisement image (half-screen, right side)
- Set interval and display duration

---

## Meeting Boards (Pro)

- Multi-room overview screens showing status of multiple rooms at once
- Configurable room selection per board
- Designed for lobby or hallway displays
- Room categories — group the rooms of a board into named sections (e.g. "Downstairs", "Floor 2") by dragging them into categories in the board editor; rooms are shown per category on the board with a labeled section divider, and rooms left ungrouped appear last under "Other"
- Category order is set per board, so the same rooms can be ordered differently on each board
- Meeting organizer shown per room (card, grid and table view), using the real organizer from the calendar
- Today-only scope — the "next up" column and the "available until" text only consider bookings on the current day (in the viewer's timezone). A room whose next booking is on a later day shows "-" and "available until end of day" instead of a date-less time range that looks like it is happening today

---

## Display Profiles (Pro)

Reusable sets of display settings ("themes") so an admin can configure many displays at once
instead of one by one.

- Create, edit and delete **profiles** per workspace. A profile holds the same **sections** as an
  individual display: Behavior, Display, State texts, Branding and Advertisement — **including the
  images** (logo, background, advertisement image), so one upload covers every room that follows the
  profile. A display can still upload its own, which overrides the profile for that display only.
- The **Profiles** page is an overview of cards, like Boards: per profile how many displays follow it,
  whether booking and check-in are on, and when it last changed. A card opens the profile's edit page,
  which also lists its displays and holds Delete. Creating or saving a profile stays on that page
- **Save as profile**: the Customize page of a display can turn its settings into a new profile. The
  profile gets the display's settings as they are now, its own and what it inherited, with copies of
  its images. The display then follows the new profile, so other displays can be linked to it.
- **Assigning** happens from the Displays tab: select displays with checkboxes and assign a profile in
  bulk, or unlink them. Assigning clears the selected displays' own settings so they genuinely follow
  the profile; a warning first states how many displays that affects. Unlinking keeps their values.
- One display can also be linked, switched or unlinked in the **Profile** card on its Customize page.
  There, sections with their own settings keep them (marked Own settings, with Follow profile next to
  them); the other sections follow the new profile, or the defaults without one.
- The Displays overview shows each display's linked profile, marked **Customised** when at least one
  section deviates. The profile's own **Used by** list names each display by its display name, which
  is the unique one.
- Linked displays inherit the profile's settings **live** — editing the profile updates every linked
  display automatically.
- **Inheritance is per section.** Each section on a display either follows the profile or has its own
  values, shown with a "Follows profile" / "Own settings" badge. Saving a section is what detaches that
  one section — the others keep following the profile. Every section has a "Follow profile" action to
  hand it back, plus "Reset all sections to profile" for the whole display.
- Deleting a profile **copies its values onto the linked displays** as their own settings, so rooms keep
  behaving exactly as they did instead of silently reverting to defaults.

---

## Team & Workspaces (Pro)

A workspace is the shared container for displays, boards, calendar accounts and settings — and the
unit that billing is based on. Colleagues work together inside one workspace instead of each keeping
a separate account with its own invisible set of displays.

### Roles

| | Owner | Admin | Member |
|---|---|---|---|
| Manage displays, boards, profiles, calendar accounts | ✓ | ✓ | ✓ |
| Rename the workspace | ✓ | ✓ | |
| Invite colleagues, withdraw invitations | ✓ | ✓ | |
| Change roles, remove members | ✓ | | |
| Billing and subscription | ✓ | ✓ | |
| Team page (members, invitations, join requests) | ✓ | ✓ | |

Members do not get the Team page and do not see what the workspace costs: the Billing page only tells
them whether it is on Pro and who to ask. They leave a workspace from Settings.

### Invitations
- Invite by email address as Admin or Member; ownership is never handed out by invitation
- One click from the email joins the workspace — no separate sign-up step and no second login email
- Valid for 7 days; can be re-sent (which invalidates the previous link) or withdrawn
- Someone signed in under a different address is told so, instead of silently joining the wrong account
- Removing a member takes away their access only — everything they created stays in the workspace

### Joining your company's workspace
- Someone signing up with a company address whose domain already has a workspace is offered to join it
  instead of starting a new one (free email providers never match)
- Asking to join emails the owners and admins, who approve or decline from a link; approving follows
  the same Pro rule as inviting. Approved: the requester lands in the workspace and their empty sign-up
  workspace is removed. Declined, or "set up a separate workspace": they continue with their own

### Bringing existing data along
- While accepting an invitation, an invitee can move their own displays, boards, devices and calendar
  accounts into the workspace they are joining
- Their old workspace is left behind empty, and can then be deleted from the Team page

### Switching and managing workspaces
- Workspace switcher in the top bar, always visible, showing the current workspace and your role
- Rename a workspace, or create an additional one (for a second site, for example)
- Delete a leftover **empty** workspace yourself, provided you own it, you are its only member, it is
  not being billed, and you still administer another workspace

### Billing
- Billing is per workspace: displays count once, boards count double
- The unit total is held on the workspace and updated the moment a display or board is added or
  removed, so the figure on the Team page, the subscription quantity and the invoice are always the
  same number
- Adding or removing a display or board resizes the subscription straight away instead of waiting
  for the next scheduled sync, and lands on the workspace's billing history
- **No per-user charge** — inviting colleagues costs nothing
- Owners and admins can start and manage a subscription; ordinary members are pointed at them rather
  than shown a button that fails
- A workspace on trial is simply an activated workspace: the trial converts to a paid subscription on
  its own, so nothing on the dashboard asks anyone to buy. The workspace page carries the countdown,
  the date the subscription starts, and what the current usage costs per month
- A workspace that already has a subscription cannot start a second checkout
- Coming back from a checkout opens a welcome dialog on the overview, with confetti and what Pro
  unlocks. Until the subscription webhook has arrived it says Pro is being activated and checks again
  every two seconds, for up to a minute
- A paid workspace carries its plan as a label beside the logo: Pro in blue, Enterprise (the agreed
  plan label an admin sets) in amber, Non-profit in green. A free workspace has no label. The sidebar is a little wider for the two
  longer labels (Enterprise, Non-profit) so they fit.
  The workspace switcher says the plan in words: Free plan, Pro plan, Pro trial until a date,
  Non-profit plan, Pro until a date (granted), Enterprise plan
- One button on the workspace page opens the Lemon Squeezy billing portal in a new tab, to change the
  payment method, download invoices or cancel. A manually billed workspace has no portal and is
  pointed at support instead
- Owners and admins can switch a monthly subscription to yearly from the workspace page. That opens a
  fresh checkout for a year of the current usage at the current price, paid on the spot (so the card
  is checked, with 3D Secure, while the customer is there). Once it is paid the monthly subscription
  is cancelled automatically; an abandoned checkout changes nothing
- A yearly subscription is not resized when usage changes. Once a month, on the day the year
  started, usage above what was paid for is invoiced for the rest of the year. Less usage is never
  credited. The day before renewal the subscription is set to the usage at that moment, so the new
  year is billed for what is actually used
- A yearly workspace can ask to go back to monthly. The paid year runs out first; the day before
  renewal it switches, so the renewal bills a month. Until then the request can be taken back
- `app:report-yearly-subscriptions` lists yearly subscriptions whose quantity at Lemon Squeezy
  differs from usage, without changing anything
- Besides a Lemon Squeezy subscription, Spacepad can put a workspace on one of two arrangements:
  **manually billed** (invoiced by us, at a per-workspace unit price) or **unlimited** (Pro for free,
  for a non-profit deal or a test account: never charged and no price shown). A workspace is on
  exactly one of the three
- **Cancel from the workspace page**: owners and admins cancel the subscription right there, after one
  short question about why. Pro stays active until the end of the paid period, and the page shows that
  date. A subscription cancelled through the billing portal or a Lemon Squeezy email gets the same
  question on the dashboard, once; taking the cancellation back removes it
- **Back to the free plan**: the free plan keeps one display on. When a trial or subscription has
  definitively ended (the expiry webhook, or the scheduled catch-up for a missed one), or two workspaces
  are merged without Pro, the oldest display stays active and the others are paused (`paused_for_plan`).
  The same action runs in every case and can run again without changing more. A failed payment that is
  still being retried changes nothing
- The overview lists them under Needs attention ("2 displays are paused") with why and an Upgrade
  button, and a popup with the paused displays opens once after every sign-in. On the Displays page, Make active
  picks which display stays on
- Upgrading brings back the displays the free plan paused; displays someone paused by hand stay paused.
  Pausing or resuming a display by hand takes it out of the free plan's pause

---

## Web Portal

- **Sign in and create an account** on one page: Microsoft, Google or a magic link by email. Creating an
  account asks only for the email address
- **Onboarding** — four steps up front: workspace (organisation or personal), your organisation (how
  many rooms, where, what you need it for, which shapes the plan we suggest), your current setup
  (tablets, and what you use now so we can help you move over) and start; each step
  skippable except the first (how you use Spacepad) and the last. The workspace name is suggested from the company domain. Without tablets
  you can ask for the hardware guide. It ends with a choice: set up the first display or look around
- **Display setup** — three steps (calendar, room, tablet), from the end of onboarding or the portal.
  Connecting a calendar returns to the setup, the display is created from a room picker, and someone
  without admin rights can email a request to their IT admin. The tablet step is also the end: it
  updates the moment a tablet pairs ("… is connected") and lists what to do next (add
  another display, customise it, go to the overview), with or without a tablet
- **Overview** — a greeting with how things stand, an upgrade banner on a free workspace (what Pro
  adds, from $8 per display a month), "Needs attention", key figures (displays online, rooms free,
  bookings today, calendars), a Displays card with the first five displays and the same inline actions
  as the Displays page, Boards and Profiles cards side by side with a line on what each is (Pro), quick actions (book a room, see every room
  live, display settings, invite a teammate, create a board), the
  pairing code and the setup checklist (a step the workspace does not need, like inviting a teammate
  or making a board, can be ticked off by hand and unticked again). The calendars figure is a health check: all connected and
  reachable, or what needs fixing. Read from the cached events, so it never calls a calendar provider
- **The overview stays quiet** — its Displays card shows the displays that need a look first (no sort
  menu); a click on a row opens the details window, and Edit details, Customize, Pause and Delete sit
  in the row's menu. The Profile column only shows when a display uses a profile. Boards and Profiles rows
  open their editor on a click (a board keeps an icon to open it), and each card links to its full
  page at the bottom ("Show all 9 displays") once it holds more than it shows
- **Sorting displays** — the Displays page has a Sort
  menu: name A to Z (default), name Z to A, needs attention first (sync failed, calendar not loaded,
  tablet offline, no data yet, paused, then rooms that work), free first, in use first. It
  remembers the choice in the browser
- **Room and Devices are separate columns.** Room is what the calendar says about the room (Free,
  In use, Waiting for check-in, Not loaded, Sync failed, No data yet, Paused); Devices
  is whether its tablets are online (Online, Offline with last seen, No tablet). A room with an
  offline tablet still shows Free or In use. The status filter also finds Tablet offline and No tablet
- **Adding a display** — the first display walks through Calendar, Room and Tablet ("Set up your
  first display"). Every display after that is "Add a display": it starts at the room, where the
  calendar account is picked or a new one connected ("Connect another calendar"), and returns to the
  same flow with that account picked. When an account lost access, the room step offers "Sign in
  again" for it right there. Connecting a calendar is one window everywhere: Microsoft 365, Google
  Workspace or CalDAV, where CalDAV asks for the server details in the window itself
- **Display actions** — every display row on the Displays page has Details and Customize (profile,
  look and behaviour) inline; Edit details (names, location, calendar), pause or resume,
  troubleshooting and delete sit in the "more" menu. The Details panel has Edit details and Customize
  side by side. Edit details opens a small window (name in the portal, room name on the tablet, location,
  seats, and the room or calendar it shows, picked from the workspace's connected accounts with a link
  to connect another one) and is free on every plan; on a free workspace only Customize explains Pro.
  The two never overlap: Edit details is what the display is, Customize is how it looks and behaves.
  The Devices column counts the tablets on a display (an info icon lists them with online state) and
  shows when its calendar last synced; under the display name sits the room name on the tablet
- **Advertisement** is a workspace feature an admin switches on (Admin, Workspaces). Without it the
  Advertisement section does not show on displays or profiles. Workspaces that already ran
  advertisements kept it when this moved from a per-user flag
- **Live view** — its own page in the sidebar (marked "New"): every room right now as a timeline or
  cards, refreshed every minute, with a coloured bar per room for its status. The timeline is a day
  calendar over the whole day that scrolls sideways; a click on a meeting shows its details (organiser,
  location, online meeting link). Other days are fetched live from the calendars with a loading
  indicator (previous, next, today, pick a date). "Book a room" on the overview opens this page with
  the booking window
- **Needs attention** — one card with a row per item: a coloured bar, the title with its tag, what
  to do and one button. A calendar account that needs signing in again (expired token, changed
  permissions) is an "Action required" notice on the overview and the Calendars page, with a button that
  starts the sign-in for that account; rooms whose meetings could not be read for another reason (an
  outage, refused access) are listed in an "Attention" notice and show as "Not loaded" in the timeline
- **Alerts from Spacepad** — an alert an admin sets by hand (for example a Microsoft 365 outage) shows
  on the overview while it runs, in its "needs attention" list (not on the other pages), for
  every workspace or only for workspaces with a calendar account of that provider. Seven types, each
  with its own label and colour: Info, New, Maintenance, Attention, Service degradation, Action
  required and Resolved. An alert can carry an image and can open as a popup: the message itself
  (image, type, title, text) right after signing in, one by one with "Next" when there are several.
  "Got it" on the popup, or the × on its row, is done with the alert for that user: it no longer
  shows anywhere in their portal. Admins create, schedule, edit and end alerts (and upload or remove
  the image) in the "Alerts" tab of the admin panel, with a preview of the row
- **Error toasts** — server errors, a lost connection and unexpected script errors show as a toast at
  the bottom right instead of an error page or nothing
- **Confirmation toasts** — short-lived messages (switched workspace, saved, booked) are toasts at the
  bottom right as well, never a bar across the page. The sign-in page keeps its errors next to the form
- **Managing meetings from the portal** — every workspace member can book a room (click an empty spot
  on the timeline or "Book a room") with a title, description and attendees to invite, check in, extend by 15 or 30 minutes, end a running meeting or
  cancel one that has not started, under the same rules as the tablet: Pro, a display that is not
  paused, booking switched on, booking ahead only when "allow future bookings" is on, and the room's
  extend and cancel settings. Owners and admins can always book from the portal (also ahead), even
  when booking at the door is switched off; members follow the room's booking settings
- **Displays** — list with live status, calendar, tablet and profile, filters, bulk profile assignment,
  and a details window per display (deep-linkable) with its tablets, calendar, today's bookings,
  profile, pairing code and actions. The overview opens the same window, without leaving the page
- **Team** — invite colleagues, manage roles, pending invitations and join requests
- **Billing** — plan with how its units add up (displays once, boards double, team members free), checkout, billing portal, monthly or yearly, cancel with a
  reason, license key on self-hosted
- **Upgrade dialog** — every Pro label and locked action opens it on the feature that was clicked,
  with a picture of that feature and Pro and Enterprise side by side. Both start with the 14-day
  trial; choosing Enterprise also emails sales so they can reach out about a demo, an SLA and a quote
- **Settings** — rename, create another workspace, leave or delete a workspace
- **Account** — your details, your workspaces and deleting your account
- **Display configuration** — one screen per display with Behavior, Display, State texts, Branding and
  Advertisement sections, each following its profile or holding its own values, with a live preview
  of the tablet that follows unsaved changes. Every option has inline help
- **Profiles** — its own page with the profiles, the displays on each and an editor with the same
  live preview; displays are assigned in bulk from the Displays page
- **Display diagnostics** — connection health, last sync, troubleshooting info, and a one-click reset of an errored calendar account's status so a fresh token is attempted
- **Calendars** — connect and manage Google, Microsoft and CalDAV accounts, choose the booking method,
  upload a Google service account, Microsoft admin consent, and per source how many room calendars are in use (hover for which, and on which displays)
- **Boards** — list and editor on one page. The list draws a sketch of each board (theme, title,
  layout, room names) instead of loading the live page, so many boards stay fast; the editor shows the
  live board on a TV frame with a loading indicator
- **Usage / analytics** — display activity statistics
- **Roadmap** — public feature roadmap with community voting and status tracking
- **Help / FAQ** — searchable help center covering setup, integrations, troubleshooting, and billing
- **Workspace profile** — after the first display, owners and admins of a business workspace see two
  optional one-click questions on the dashboard: how many rooms they want to show, and what they used
  before. Every answer is saved on its own, and the card goes away once answered or closed

---

## Internationalization

The tablet app is fully localized in:

- English
- Dutch
- French
- Spanish
- German
- Swedish

---

## Platform Support

- **Tablet app**: iOS and Android
- **Web portal**: all modern browsers
- Responsive tablet UI adapts to phone, portrait, and landscape orientations
- Font and layout scaling based on device dimensions

---

## Plans

Plans apply per workspace. Usage is measured in units: a display counts as 1, a board as 2. There is
no charge per team member.

### Free
- 1 active display (more displays need Pro; see Billing for what happens after a subscription ends)
- Real-time calendar sync
- Basic event viewing
- Single user — inviting colleagues requires Pro

### Pro
- Unlimited displays
- All display settings (check-in, booking, extend, cancel permissions, organizer, etc.)
- Full customization (logo, background, fonts, state text, advertisement)
- Future bookings
- Meeting boards
- Team collaboration — shared workspaces with Owner / Admin / Member roles, at no cost per user
- Priority support

### Non-profit
- Pro for free with up to 3 displays, set by an admin. Another display asks them to upgrade to paid
  Pro, as the free plan does after its first display; more than 3 live displays are paused, oldest kept
- The Billing page shows "Pro for free, up to 3 displays" and still offers paid Pro

### Pro for a time
- An admin gives Pro until a date, without a subscription or a card (14, 30 or 90 days, or any date)
- After the date the workspace is on the free plan: the scheduled catch-up pauses the extra displays.
  The Billing page shows the end date and offers paid Pro

### Admin plan settings
- Per workspace one billing mode: Lemon Squeezy, Manually billed, Unlimited, Non-profit or Pro for a
  time. Changing it moves the displays along: a higher limit brings paused displays back, a lower one
  pauses the extra ones (taking someone off Unlimited works like a subscription that ended)
- An "Agreed plan" label (Community, Pro or Enterprise) as a note for admins, shown next to the plan
  on the workspace page and in the list; it changes nothing
