# History CSV format

Apply filters on **History** and choose **Export results (CSV)** to download
all matching plays on the selected server, including those on other pages.
If you change a filter, apply it before downloading. You can also choose
**Settings > Data & Media > Export CSV** to set filters separately, preview
the count or reset to all History. With login enabled, both the preview
and the download require an owner or administrator account.

The file uses UTF-8 with a byte order mark, comma separators, RFC 4180 quoting
and one play per row. Dates use `YYYY-MM-DD HH:MM:SS`. The source installation's
IANA timezone is stored with every row. Version 2 also includes Unix timestamps
when the original moment is known, so repeated clock times during a daylight
saving change can be restored correctly. The first column identifies the
format version. Version 2 uses this exact column order:

```text
jellydash_history_version
jellydash_timezone
session_key
started_at
updated_at
ended_at
user_id
user_name
item_id
item_type
series_name
item_name
season_ep
library
library_resolved_at
play_method
play_method_detail
client
device
source_video_codec
source_audio_codec
source_container
target_video_codec
target_audio_codec
target_container
is_video_direct
is_audio_direct
transcode_reasons
watched_sec
runtime_sec
is_finished
watch_duration_sec
started_at_epoch
updated_at_epoch
ended_at_epoch
library_resolved_at_epoch
```

`jellydash_history_version` is `2` for every exported play and
`jellydash_timezone` contains an IANA name such as `Europe/Prague`. Optional
values are empty. Boolean values are `1`, `0`, or empty when Jellyfin did not
report them.
Transcode reasons remain JSON so the Jellydash importer can restore the
original list without guessing where one reason ends and another starts.

`watched_sec` keeps the existing value used for progress calculations. New live
plays store sampled viewing time separately in `watch_duration_sec`. Playback
Reporting imports use the session duration reported by that plugin. An empty
duration means the row predates this distinction, so its watch-time contribution
is an estimate based on `watched_sec`. Exporting older rows does not invent a
duration or a Unix timestamp.

Live duration starts at the first observed sample. It counts advancing playback
between samples at most two minutes apart, allows for playback speed, and skips
paused, stalled, backward-seek and longer-gap intervals. It cannot reconstruct
viewing that happened before collection started or while polling was offline.

Each viewing has its own `session_key`. Replaying an item within the same
Jellyfin session creates a separate play, preserving the completed viewing
and its watch time. Treat this field as an opaque play identity in backups.

Item and series titles, user names, library names, clients and devices support
up to 16,383 UTF-8 characters per value. Longer values are rejected for that
stream and logged; collection continues for the other streams.

## Spreadsheet safety

Media titles, user names and other text can begin with characters spreadsheet
apps interpret as formulas. Jellydash prefixes those cells with an apostrophe.
A literal value that already begins with an apostrophe receives a second one.
This keeps the export safe to open and makes the transformation reversible for
the native importer.

The CSV keeps the furthest position and viewing time. The first and last
sampled positions on the playback timeline, saved filters and collection
interruptions aren't part of this format. Keep a database backup if you
need the original playback samples and interruption log.

The database row ID and notification flag are intentionally excluded. They are
local implementation details and must not be reused when moving plays between
Jellydash installations.

## Importing

Open **Settings > Data & Media > Import play history** and choose **Jellydash CSV**. Jellydash
validates the complete file and previews how many plays are new or already
present before enabling the import. The write is transactional, so a failure
cannot leave half of a backup in History. Existing plays are skipped and every
restored play is marked as already notified.

Playback samples captured while a restore holds the database are queued and
retried by a later collection pass, even if playback has ended. They keep
their original observation times and do not add time from unobserved gaps.

Pending samples are stored in `var/cache/history-samples`, within the runtime
volume persisted by both bundled Compose setups. Keep this directory when
replacing the container. Custom installations can set `HISTORY_SAMPLE_QUEUE_DIR`
to another persistent, writable directory. Collection reports a failure while
samples are waiting to be recorded.

Version 1 backups are still accepted with their original header, which ends at
`is_finished`. They restore with empty duration and Unix timestamp fields.
If an older row has an ambiguous clock time during a daylight saving change,
restore it using the source timezone. Converting that row to another timezone
is rejected because the file cannot identify which occurrence was intended.
Version 2 rows with Unix timestamps can distinguish those occurrences.

Jellydash accepts only the exact documented headers and supported format
versions. It rejects files it cannot restore safely.
