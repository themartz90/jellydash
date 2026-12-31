# System status

Open **System status** beside Settings to check Jellydash's background work.
The same link is in the mobile menu. It stays available when the sidebar's
CPU and RAM card is hidden.

The panel shows Jellyfin collection, Jellyseerr sync, library refreshes, and
notification workers. Each row includes its last successful check. Collection
can be healthy when nobody is watching: a successful check with no active
sessions still counts.

## Reading the checks

- **Healthy:** the background worker completed a recent check.
- **Checking:** a worker started a check and has not finished yet.
- **Delayed:** a check is overdue, a delivery lease expired, or notifications
  are waiting for another delivery attempt.
- **Failed:** a worker or delivery attempt failed. The row gives a short reason.
- **Disabled:** the service or notifications are not configured or enabled.
- **Unknown:** there is no recorded check yet, clock readings disagree, or Web Push
  has no subscribed devices.

An overdue check means more than three configured intervals have passed,
with a minimum allowance of 90 seconds. The intervals come from
`POLL_INTERVAL` (10 seconds while idle by default, 5 seconds while active), `SEERR_POLL_INTERVAL` (120 seconds),
and `LIBRARIES_CACHE_TTL` (300 seconds). A worker that starts but does not
finish uses the same allowance.

The panel reads stored results every 30 seconds while the page is visible.
Opening the dashboard does not mark a background worker healthy. The checks
come from `history:poll`, `seerr:poll`, and `libraries:warm` in
`bin/console.php`. Docker starts these workers by default. If you schedule
them yourself, keep the interval settings consistent with that schedule.
With several Jellyfin servers, Docker uses `history:watch` to poll each active server independently. For a cron job, `history:poll` still runs one pass and exits. The Jellyfin collection and library checks in this panel describe the original server. Now Playing shows which servers answered its most recent live checks.
`POLLER_ENABLED=false` disables the built-in Docker loops; recorded checks
from an external schedule can still appear.

For playback and Seerr alerts, Jellydash checks the destinations selected
for that event. A working channel selected only for Seerr doesn't count
towards playback notification health.

Notification health shows worker freshness, pending retries, expired delivery
leases, and the last attempted delivery batch. A failed delivery remains
visible through idle runs until a later batch succeeds. Success means at
least one selected channel accepted each notification in that batch.
It does not confirm delivery through every channel or that a person read it.
Older delivery failures from before this feature are not reconstructed.

If a check fails, start with the reason shown in the panel and the worker
logs. For access failures, check the token and permissions. For timeouts,
check the service connection. For delayed workers, check their schedules.
The separate CPU and RAM card describes the machine running Jellydash.

## History collection interruptions

If you manage Settings, open **History collection interruptions** in
System status to see when each server's checks stopped or failed and when
collection resumed. A poll that couldn't save its sample can leave a gap.
A later delay in processing a sample already saved for retry doesn't.

Jellydash also flags a gap when more than three polling intervals pass
without a check, with a minimum allowance of 90 seconds. It counts from
the first expected check that didn't arrive. This can happen when the
poller is stopped, including during maintenance.

Statistics, viewer profiles and both recaps show a warning when a single
interruption lasts at least five minutes. Change the minimum in **Settings >
Tracking & Exclusions > Playback tracking**. Choose **Any interruption** to
see the warning for short gaps too. When all the gaps are shorter than the
minimum, there's just a note at the end of the report. System status still
lists each interruption. This setting doesn't affect notifications.

Once collection resumes, **Dismiss** turns the warning into a short note.
Your browser remembers the interruptions in that report for your account
and server. A new interruption that meets the minimum brings the warning
back. Recap images still mention gaps of any length, even after you dismiss
the warning.

A gap can't tell you whether anyone was actually watching. Each server
keeps up to 96 interruptions that were
ongoing or ended within the last 400 days. The log starts with the first
check after the feature is installed. It can't reconstruct earlier gaps.

To get an alert, choose a destination for **Jellyfin unavailable** or
**Jellyfin available again** under **Settings > Notifications > Alerts &
Quiet Hours**. Jellydash needs repeated failures to reach the sessions
endpoint, or repeated HTTP 500, 502, 503 or 504 responses, spanning the
wait you chose. A successful check after a confirmed outage can send a
recovery alert even if you only enabled recovery. A stopped poller, rejected
credentials or a busy database alone won't trigger an outage alert. A
stopped poller can't send alerts while it's down.

## Copy diagnostics

**Copy diagnostics** copies Jellydash and PHP versions, database type,
timezone, check states, timestamps, intervals, and retry counts. It excludes
credentials, service URLs, user names, viewing titles, the interruption log,
and raw logs. If the
browser cannot copy automatically, a text box lets you select and copy it.

The endpoint follows the same optional login rules as Settings. Nothing is
sent to another service by opening the panel or copying diagnostics.
