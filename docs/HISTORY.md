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
  threshold (90% by default, editable under **Settings > Tracking & Exclusions >
  Playback tracking**). If a user resumes near the end of an item, a short viewing can reach
  100% and show the check without claiming the full runtime was watched in that
  session.
- **Estimated time** only appears on older entries saved before measured
  viewing time existed. Playback Reporting imports provide duration rather than
  a playback position, so their position is shown as unavailable.

## Finding the same plays again

Apply your filters, then open **Saved filters** and give the selection a name.
For example, save your living room TV and the **Audio only** filter together.
Relative periods such as **This month** move with the calendar. A specific
date range stays fixed. Opening a saved filter starts on page one.

Saved filters live in this browser, separately for each Jellydash account and
Jellyfin server. They can include search terms and viewer names. On a shared
computer, use separate browser profiles if you want to keep those private.
Clearing site data removes them.

Expand a play and open **Playback timeline** to see separate viewings of
that item by the same viewer on this server. The timeline looks across all
dates and keeps your place in the original results. Hidden plays stay hidden.
For a movie, it also follows [confirmed replacements](MOVIE_REPLACEMENTS.md).
If the selected play has no Jellyfin user ID, Jellydash can only match other
plays without an ID that have the same recorded name.

The first and last positions are the ones Jellydash actually sampled. Someone
can seek backwards, so the last position can be earlier than the furthest
point on the progress bar. Older plays may have no first position. A missing
sample stays blank. Live TV has no playback timeline.

## Library totals

The totals on **Libraries** include every visible play in History for the
selected server. Each bar shows a library's share of those plays. Switch to
**Watch time** to see how much of the total viewing time it accounts for.
The ≈ sign means the calculation includes estimated time.

Jellydash matches the library name saved with each play to the current
libraries on that server. **Unmatched plays** lists names that have no
match or more than one match, along with plays that have no library name.
For example, if you split Anime into two libraries, the old plays stay
under Anime. Use **View History** beside a name to check those plays.

Until Jellyfin confirms a library, History can show a name based on the
media type, such as Movies or TV Shows. If you have a library with that
name, the card includes those plays and marks the name as unconfirmed.

## Statistics and recaps

**Most Watched** ranks shows and movies separately across all recorded
history. Choose **Plays** or **Watch time** to change the order. **Trending**
counts distinct viewers in the selected period and uses your choice to
break ties. The switch starts on **Plays**. Your browser remembers the
same choice for Statistics and Libraries.

Use **Previous period** and **Next period** in Statistics to step through
7 days, 30 days or 12 calendar months. For a transcoding reason, open the
count to see all matching plays or the client beside it to see just that
client's plays. A play with two different reasons counts once under each.
Jellydash groups known spellings of the same reason together.

The conversion type comes from Jellyfin's playback details. Converting video
takes precedence if both tracks changed. **Audio only** means the video
stayed direct and the audio changed. A remux keeps both tracks direct.
If the details are insufficient, Jellydash leaves the conversion unspecified.
Older entries may include codec reasons inferred by earlier versions. There's
no reliable way to separate those from reasons Jellyfin actually reported.

**Monthly recap** covers a completed month. **Year in Review** includes
the current year so far and previous years with recorded plays. Both use
visible History for the selected server and optional viewer. Titles are
ranked by viewing time. If library exclusions are in use, a title can be
missing from the rankings until Jellydash knows its library.

The calendar groups plays by the day they started in Jellydash's timezone.
Pick an active day or a month to open its History. Use the arrow keys to
move between days and Enter to open a link. A quiet day can also be a day
when Jellydash wasn't collecting. Check the [collection log](SYSTEM_STATUS.md#history-collection-interruptions)
if a period looks incomplete.

Before sharing a recap, check the image preview. **Hide in this image**
lets you leave out viewer names and initials, profile pictures, or media
titles and posters independently. These choices affect the image only.
The filename contains the period, even for an individual viewer. The
remaining numbers and viewing patterns may still identify someone.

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
