# History and viewing time

History tracks both viewing time and furthest playback position.

- **Viewing time** is the active watch time Jellydash measured across playback
  samples. Pauses, stalls, and forward seeks do not add fake watch time, and
  gaps longer than two minutes do not add viewing time. Slow-reporting clients
  that update their position less often than Jellydash polls keep their full
  watch time once the next position update arrives, and watch time before a
  pause or after resuming is preserved.
- **Progress bar** shows the furthest playback position Jellydash observed as a
  percentage of the runtime.
- **Completion check** appears once playback reaches the configured completion
  threshold (90% by default, editable under **Settings > Tracking > Short
  plays**). If a user resumes near the end of an item, a short viewing can reach
  100% and show the check without claiming the full runtime was watched in that
  session.
- **Estimated time** only appears on older entries saved before measured
  viewing time existed. Playback Reporting imports provide duration rather than
  a playback position, so their position is shown as unavailable.

## Background collection, stops, and restarts

The background watcher runs continuously in the background, polling Jellyfin
every 5 seconds while playback is active (or finishing) and every 10 seconds
while idle (`POLL_INTERVAL` sets the idle interval).

Jellydash starts a separate viewing when it observes:

- a new Jellyfin `PlaySessionId` on the same client,
- the client returning to idle or switching to another item, or
- the connection disappearing from Jellyfin's active sessions across three
  consecutive healthy checks (so a single brief blip does not split a play,
  while closing a TV app or browser tab still finalizes the viewing and records
  its end time).

Pausing and resuming keeps the viewing together. Offline playback that never
appears in Jellyfin's live sessions cannot be captured by the live collector.

## Backups

Keep the full database in backups. Current connection state and the receipts
used to reject duplicate observations are application data. Pending samples and
capture ordering live in `var/cache/history-samples` by default, or the
configured `HISTORY_SAMPLE_QUEUE_DIR`. Preserve that directory when moving a
running install. Deleting it can lose observations that have not yet reached
the database and can split an ongoing viewing when tracking resumes.
