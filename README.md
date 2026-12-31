<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="docs/assets/banner-dark.png">
    <img src="docs/assets/banner-light.png" alt="Jellydash" width="440">
  </picture>
</p>

<p align="center">
  A self-hosted dashboard for your Jellyfin server. See who's watching, keep a play history, follow downloads, explore viewing statistics and get notifications on your phone.
</p>

<p align="center">
  <a href="https://jellydash.madebymartz.com">jellydash.madebymartz.com</a>
</p>

<p align="center">
  <img src="public/assets/img/languages/us.svg" width="16" alt="">&nbsp;English &thinsp;<img src="public/assets/img/languages/cz.svg" width="16" alt="">&nbsp;Čeština &thinsp;<img src="public/assets/img/languages/de.svg" width="16" alt="">&nbsp;Deutsch &thinsp;<img src="public/assets/img/languages/ar.svg" width="16" alt="">&nbsp;Español (Argentina) &thinsp;<img src="public/assets/img/languages/es.svg" width="16" alt="">&nbsp;Español (España) &thinsp;<img src="public/assets/img/languages/fr.svg" width="16" alt="">&nbsp;Français &thinsp;<img src="public/assets/img/languages/it.svg" width="16" alt="">&nbsp;Italiano
  <br>
  <sub>7 languages available · <a href="docs/TRANSLATIONS.md">Translation guide</a> · <a href="https://github.com/themartz90/jellydash/discussions/40">Translation discussion</a></sub>
</p>

---

## What is Jellydash?

Jellydash is a monitoring dashboard for [Jellyfin](https://jellyfin.org). If you know Tautulli from the Plex world, this is that idea, built for Jellyfin. It runs in Docker alongside your server and helps you check:

- Who is watching right now, and is it transcoding?
- What did people watch this week?
- Which shows and movies are the most popular on my server?
- Did someone just request something new in Jellyseerr?
- What is downloading, and did the latest downloads finish?
- What maintenance tasks are running on Jellyfin?

It's supposed to be lightweight, without too much bloat and (hopefully) nice looking!

You can install Jellydash on your phone as a PWA and get alerts when someone starts watching. Alerts can go through Telegram, Pushover, Discord, ntfy, Gotify or Web Push, whatever you already use.
I may work on an open-source Android app in the future.

The project is still young and under active development.

## Screenshots

The viewing activity is fictional. Movie and TV artwork comes from [TMDB](https://www.themoviedb.org).

| Now Playing, actively streaming | Now Playing, all quiet |
| --- | --- |
| ![Now Playing with two active streams](docs/assets/now-playing-active.png) | ![Now Playing with no active streams](docs/assets/now-playing-idle.png) |

| History | Jellyseerr requests |
| --- | --- |
| ![History](docs/assets/history.png) | ![Jellyseerr](docs/assets/jellyseerr.jpg) |

| Trending and Most Watched | Statistics |
| --- | --- |
| ![Trending](docs/assets/statistics-trending.png) | ![Statistics](docs/assets/statistics-overview.png) |

![Downloads with a processing job and two waiting jobs](docs/assets/downloads.png)

<p align="center">
  <img src="docs/assets/mobile-idle.png" width="270" alt="Jellydash idle view on a phone">
  &nbsp;&nbsp;
  <img src="docs/assets/mobile-playing.png" width="270" alt="Jellydash active stream view on a phone">
</p>
<p align="center">
  <sub>Now Playing on a phone, idle and streaming</sub>
</p>

<details>
<summary>More screenshots</summary>

![Devices and users](docs/assets/statistics-devices.png)

</details>

## Features

- **Now Playing.** Live cards for every active stream: artwork, user, quality, progress and the playback method (Direct Play, Remux or Transcode, with the reasons Jellyfin reports). Live TV channels from tuners like Tunarr show up too, with real program progress and a red on-air badge. Optional session controls (pause, resume, stop, and on-screen messages) are off by default; turn them on under **Settings > General**. When login is enabled, only owners can enable or use them.

- **Multiple Jellyfin servers.** Connect additional Jellyfin servers from **Settings > Connections**. See active streams from every connected server together on **Now Playing > All servers**, or pick one server in the sidebar for its History, Statistics, recaps, Libraries and Server Activity.

- **History.** Jellydash records play history in the background, even when nobody has the dashboard open. Save a filter you use often, export the matching plays or open a movie's playback timeline to see where someone stopped and picked it up again. You can also import existing Jellyfin or Emby Playback Reporting history under **Settings > Data & Media**. See [History and viewing time](docs/HISTORY.md) for how recorded time, position and separate viewings work.

- **Saved posters.** Keep Jellyfin's selected posters, including custom artwork, with recorded History after media is deleted. Online recovery fills missing posters using verified TMDB IDs, with manager review for uncertain matches. It can also help older entries whose images were already lost. See [Saved posters](docs/ARTWORK.md).

- **Statistics.** Step through previous periods and open a chart in History to see the plays behind it. Rank your most watched shows and movies by plays or watch time. Trending shows what reached the most viewers in the selected period. The Transcoding insights section separates video conversions, audio-only conversions and remuxes. You can see which client came up most often for each reason.

- **Monthly recap and Year in Review.** Open Statistics to look back at a completed month or any year in History, for the whole server or one viewer. Pick a day on the yearly calendar to open those plays in History. You can hide names, profile pictures and titles before saving a recap image.

- **Libraries.** See item counts and each library's share of plays or watch time. Jellydash picks up new libraries automatically. If you rename or split a library, plays under the old name still count towards the totals. You can find them under [Unmatched plays](docs/HISTORY.md#library-totals).

- **Server Activity.** A dedicated page for Jellyfin maintenance tasks, recent task results and activity events, with date, type, severity and user/system filters. With Jellydash login enabled, it is available to owners and admins. See [Server Activity](docs/SERVER_ACTIVITY.md) for access and activity log limits.

- **System status.** Check when History collection was interrupted, whether the library refresh and request sync ran, and which notification retries are waiting. Copy a diagnostic summary without service URLs, credentials, or viewing details. See [System status](docs/SYSTEM_STATUS.md) for what the checks mean.

- **Monitoring exclusions.** Hide selected Jellyfin users from Now Playing, History, Statistics, and history exports, and stop collecting new activity for them. Existing rows are kept. See [Monitoring exclusions](docs/MONITORING_EXCLUSIONS.md) before enabling this setting.

- **Seerr requests** (optional). Browse the request queue, open request details, and manage requests if your dashboard allows it. [Setup and permissions](#seerr-requests)

- **Downloads** (optional). Follow SABnzbd, qBittorrent, Transmission, Deluge and NZBGet clients on one page. See current jobs and up to 20 recent matching results. Jellydash only reads their status; queue changes still happen in the downloader. See [Downloads setup](docs/DOWNLOADS.md).

- **Arrs** (optional). Connect one or more Sonarr and Radarr instances right in **Settings > Connections** (no `.env` variables needed). See an upcoming calendar, active queue with import warnings, system health, library status counts, disk space, and missing items. The sidebar link stays hidden until at least one instance is enabled. An optional single-item Search trigger for missing entries is off by default.

- **Notifications** (optional). "Anna started watching The Office" straight to your phone or desktop, even with the app closed. Delivered through Telegram, Pushover, a Discord webhook, ntfy, Gotify, Web Push, or any combination of them.

- **Optional login.** Login is off by default for use on a trusted home network. Enable it with `AUTH_ENABLED=true` and set an initial admin username and password as described in [Optional login](#optional-login). Enable login if you expose Jellydash to the internet. For remote access, I recommend Tailscale.

- **Modules.** Jellydash can load drop-in modules that add whole new pages to the dashboard. See [docs/MODULES.md](docs/MODULES.md) if you want to build your own.

## Quick start

Use Docker Compose with MariaDB or SQLite, or install from Community Apps on Unraid. Choose your setup below.

If you're using the 2.0.1 image or an earlier release, enter the Jellyfin URL and API key in `.env` or the Unraid template before starting the container. Starting with v2.1.0, you can enter both in the browser after starting Jellydash.

### MariaDB (default)

The normal setup runs Jellydash and MariaDB together. Choose this if you want the default setup or already use MariaDB.

```bash
mkdir jellydash && cd jellydash
curl -LO https://raw.githubusercontent.com/themartz90/jellydash/main/docker-compose.yml
curl -L -o .env https://raw.githubusercontent.com/themartz90/jellydash/main/.env.example
# edit .env and set DB_PASS
docker compose up -d
```

### SQLite (optional, lighter setup)

The lighter setup runs only Jellydash and keeps its database in `./sqlite-data/jellydash.sqlite`. Choose this for a small install where you do not want a separate database container.

```bash
mkdir jellydash && cd jellydash
curl -L -o docker-compose.yml https://raw.githubusercontent.com/themartz90/jellydash/main/docker-compose.sqlite.yml
docker compose up -d
```

The SQLite file uses Docker Compose 2.24.0 or later. It starts with just the Compose file and reads `.env` when you supply one. If you're updating an existing install with an older Compose version, you can keep your current Compose file and `.env` when updating the image.

Open `http://your-host:8080` and connect Jellyfin using its server URL and an API key from Jellyfin's Dashboard > API Keys. The server address must be reachable from the Jellydash container. Both setups create the database tables automatically; you don't need to import an SQL file.

If you already set `JELLYFIN_URL` and `JELLYFIN_API_TOKEN` in `.env`, Jellydash uses them and skips the setup screen. You can also configure a new install this way.

To switch an existing connection to browser management, open **Settings > Connections**, enter the API key you want to use and save. Jellydash stores that connection in its database. Your `.env` file keeps its original values. To switch back, choose **Use environment settings**.

Login is separate and optional. To enable it, set the initial admin credentials and `AUTH_ENABLED` in `.env` before starting, as described in [Optional login](#optional-login).

If the Jellyfin server address uses a Docker hostname or another address your browser cannot reach, set **Browser URL** in the connection form. For environment-only connections, use `JELLYFIN_LINK_URL` in `.env`. The browser URL can include a reverse-proxy base path, for example `https://media.example.com/jellyfin`, but should not end in `/web`. Leave it empty to use the server address. This only changes links opened in your browser; Jellydash uses the server address for its connection and images.

Set `APP_TIMEZONE` in `.env` to your local IANA timezone so History and Statistics use the right date boundaries. Custom `docker run` setups may pass the standard `TZ` variable instead. `APP_TIMEZONE` takes priority when both are present.

Whichever database you choose, the active setup is saved as `docker-compose.yml`. Normal commands, aliases and update scripts work the same way for both.

If you want to use your own MariaDB server or mount modules, copy [docker-compose.override.example.yml](docker-compose.override.example.yml) to `docker-compose.override.yml` and adjust it there.

To set up alerts, see [Notifications](#notifications).

### Running Docker as a non-root user

If you manage the folder permissions yourself, you can set `user: "1000:1000"` under `services.app` in your Compose file. Replace the numbers with your UID and GID. Jellydash runs the web server and background jobs as that user and leaves file ownership alone.

Give that user read and write access to the folders mounted at `cache`, `var/cache`, `var/log`, `var/sessions` and `public/uploads` under `/var/www/html`. For SQLite, include `var/data` and the existing database file too. Docker's named volumes may already belong to `www-data`, so check their permissions before switching.

Leave `user` out to keep the default setup. Jellydash starts as root and prepares the folders for `www-data`.

### Connecting another Jellyfin server

Open **Settings > Connections > Jellyfin servers > Add server**. Enter the URL and an API key from the other Jellyfin server. Choose **Test** to see its reported name, edit the label if you like, and save. Everyone who can view this Jellydash installation can see activity from all connected servers.

With two or more servers connected, **Now Playing > All servers** shows streams from all of them. Each card names its server. Pick an individual server in the sidebar or mobile menu to see its History, Statistics, recaps, Libraries and Server Activity. You can keep a different server open in each tab. When importing History, check the destination shown in the preview before confirming.

Use **Disable** under **Settings > Connections** if you stop monitoring a server. Its saved History stays available for browsing and export. Downloads still shows the installation's download clients, and the Seerr queue stays associated with the original Jellyfin server.

### Unraid

Jellydash is [listed in Unraid Community Apps](https://ca.unraid.net/apps/jellydash-1vybjoi0yy69ry). On your Unraid server, open Apps, search for Jellydash, and select Install.

The [Unraid template](unraid/jellydash.xml) uses the SQLite setup for a new, single-container install. See the [Unraid setup notes](unraid/README.md) for the required fields and persistent data paths. If you already run Jellydash through Compose on Unraid, keep that installation; adding the template does not move its data.

### Updating

When upgrading from a single-server version, stop the old Jellydash web process and background workers before starting the new version. Back up the database and Jellydash's persistent data first. Once a second server has recorded plays, restore that backup if you need to return to a single-server version. Older versions can treat plays from different servers as the same session.

For both MariaDB and SQLite:

```bash
docker compose pull && docker compose up -d
```

If you installed SQLite using the first v1.2.0 instructions, you may still have a file named `docker-compose.sqlite.yml`. If there is no `docker-compose.yml` beside it, make SQLite the default once:

```bash
cp docker-compose.sqlite.yml docker-compose.yml
```

If `docker-compose.yml` is your old MariaDB setup, preserve it first:

```bash
cp -n docker-compose.yml docker-compose.mariadb.yml
cmp -s docker-compose.yml docker-compose.mariadb.yml && cp docker-compose.sqlite.yml docker-compose.yml && echo "SQLite is now the default Compose setup"
```

These commands only copy the Compose files. They do not change either database. Afterward, the normal update command above manages SQLite.

### Moving from MariaDB to SQLite

You do not need to migrate. Existing MariaDB installations continue working exactly as before. Follow this only if you choose to switch to SQLite.

Stop Jellydash first so no plays or settings change during the copy. The migration checks every copied value and leaves the original MariaDB data untouched.

Before stopping, let any History restore finish and wait for a successful
Jellyfin collection check in System status. This lets queued playback samples
reach the database. The migration copies database rows, not the
[pending sample files](docs/HISTORY_CSV.md#importing).

First preserve your current MariaDB Compose file for rollback. This will not overwrite an existing backup. Continue only when it prints `MariaDB Compose backup verified`:

```bash
cp -n docker-compose.yml docker-compose.mariadb.yml
cmp -s docker-compose.yml docker-compose.mariadb.yml && echo "MariaDB Compose backup verified"
```

Download the SQLite file and check that Docker Compose can read it while MariaDB is still running.

```bash
curl -LO https://raw.githubusercontent.com/themartz90/jellydash/main/docker-compose.sqlite.yml
docker compose -f docker-compose.sqlite.yml config -q
```

Continue after the check succeeds. The new file requires Docker Compose 2.24.0 or later.

```bash
docker compose pull app
docker compose stop app
mkdir -p sqlite-data
docker compose run --rm --no-deps -v "$(pwd)/sqlite-data:/export" app php bin/console.php database:migrate-to-sqlite /export/jellydash.sqlite --confirm-stopped
docker compose down
cp docker-compose.sqlite.yml docker-compose.yml
docker compose up -d
```

From then on, the normal `docker compose` commands manage SQLite. Keep the old MariaDB volume until you have checked the SQLite install and made a backup.

To go back to MariaDB:

```bash
docker compose down
cp docker-compose.mariadb.yml docker-compose.yml
docker compose up -d
```

### Building from source

To build the image yourself:

```bash
git clone https://github.com/themartz90/jellydash.git
cd jellydash
cp .env.example .env
# edit .env as above
docker compose -f docker-compose.yml -f docker-compose.build.yml up -d --build
```

Updating then means `git pull` and running the same command again. For a source-built SQLite install, replace `docker-compose.yml` with `docker-compose.sqlite.yml`.

Choose your language in **Settings → General → Language** or on the sign-in screen. The selector lists languages alphabetically by their own names. Jellydash remembers the choice in that browser. Media titles, server logs and messages sent to external notification channels keep their original wording.

To start new browsers in another language, set `APP_DEFAULT_LANGUAGE=cs` in `.env`. The available codes are `cs` (Čeština), `de` (Deutsch), `en` (English), `es-ar` (Español, Argentina), `es` (Español, España), `fr` (Français) and `it` (Italiano). With Docker Compose, recreate the app container to apply the change. If you maintain your own Compose file, pass the variable to the app container. English is the default when the setting is empty or unsupported. Anyone who has already chosen a language keeps that choice.

The Docker image includes PHP's Intl extension. For a direct PHP install, enable `intl` in your web server’s PHP configuration to use any language other than English.

## Downloads

Open **Settings > Connections > Downloads**, then select **Manage clients** to add a client, test its connection and choose which categories, tags or labels to monitor. You can add up to ten clients. The Downloads page appears once a client is configured, and Now Playing shows a small activity indicator. With Jellydash login enabled, an owner or admin manages these settings.

**Enable Downloads** is checked by default. Clear it in Settings to hide the page and stop collecting updates. Your saved connections and recorded results stay in Jellydash for when you turn it back on. Disabling one client affects only that client; removing a client also removes its locally stored download history.

The Docker app already runs the Downloads collector. Saved clients use your existing Jellydash database and survive normal Docker and Unraid updates without extra volume mappings or environment variables. If you run Jellydash locally without Docker, schedule `php bin/console.php downloads:poll` yourself. See [Downloads setup](docs/DOWNLOADS.md) for client-specific settings, filters, credential storage and the monitor's limits.

## Seerr requests

Open **Settings > Connections > Seerr** to connect Seerr or Jellyseerr from the browser. Enter your Seerr URL and API key, choose **Test** to verify the connection, and save. You can also keep configuring it through `JELLYSEER_URL` and `JELLYSEER_API_TOKEN` in `.env`. A connection saved in Jellydash overrides `.env` until you choose **Use .env** (or **Remove** when `.env` is unset). Credentials stay on the server and are never sent back to the browser. The integration was checked against the request API shapes of Seerr 3.5.2 and Jellyseerr 2.7.3.

Open **Seerr** in the sidebar. **All requests**, **Pending approval**, and **Failed** show the queue. Select a poster to see who requested that item, which edition they asked for, and the seasons for a series. Use **Pending approval** for quick approvals and declines, or **Failed** to retry a request. These actions are also available in the request details when they apply. **Delete request** removes that record from Seerr and leaves library files in place.

- Jellydash login is off by default. Once Seerr is configured, anyone who can open the dashboard can manage requests without a Jellydash account. Turn off **Allow management on this open dashboard** under **Settings > Connections > Seerr** for a view-only queue.
- If you enable Jellydash login, owners and admins can manage requests by default. Turn off **Allow owners and admins to manage requests** for a view-only queue. Jellydash remembers your choice separately for each login mode.

New request alerts link to the exact request. Sign in if prompted, then Jellydash opens the request. If a Web Push alert brings an existing Jellydash page forward, use **Open request** to leave that page when you're ready. A link only opens details. If Seerr is temporarily unavailable, Jellydash may show saved details with management disabled. Use **Try again** once Seerr is back.

**Open in Jellyfin** appears in request details when Jellydash verifies the match in your Jellyfin library. Jellyfin checks your access when you follow the link.

For a pending request, **Edit request** shows the seasons, destination, and quality profile choices Jellydash can verify. Saving keeps the request pending approval. Some requests only support a subset of those changes.

**Allow library file removal** under **Settings > Connections > Seerr** is off by default. It also requires request management and has a separate preference for each login mode. On an open dashboard, enabling both settings gives every visitor access to file removal.

Use **Review library file removal** in request details to check the edition and the Radarr or Sonarr instance. Confirming removes the whole movie or series edition, including its files and the service entry. This can affect other requests that share those files. Seerr keeps the request records, and the service can add the title again later. The review requires Jellydash to reach the configured library service and verify the entry. Seerr 3.5.2 supports verified Standard and 4K targets. Jellyseerr 2.7.3 supports verified Standard targets and can still show **Available** after removal.

Keep Standard and 4K libraries in separate directories. Jellydash compares the paths the services report, and differently named Docker mounts or filesystem aliases can point to the same directory.

## Notifications

Under **Settings > Notifications > Alerts & Quiet Hours**, choose where to send each kind of alert. For example, you can send playback alerts to Telegram, new Seerr requests to Discord and Jellyfin availability alerts to ntfy.

- **Playback started** and **New Seerr request** use all configured channels by default. Clear a row to skip that alert.
- Playback alerts can go out immediately or after 15, 30, 60 or 120 seconds of measured viewing time. If someone opens a movie, skips ahead to check subtitles and stops, that jump doesn't count. The worker checks on each poll. Plays older than ten minutes no longer qualify.
- **Jellyfin unavailable** and **Jellyfin available again** start off. Select a destination for either or both. The default wait is five minutes. [System status](docs/SYSTEM_STATUS.md#history-collection-interruptions) explains what counts as an outage.

Jellydash sends an alert to the selected channels that are configured. Once one channel accepts it, Jellydash marks it as delivered. If every attempt fails, Jellydash retries up to twice. If no selected channel is configured, Jellydash skips the alert.

Configure Telegram, Pushover, Discord, ntfy and Gotify directly under **Settings > Notifications**, or keep using `.env`. Each channel has a **Send test** button, an enable toggle, and a **Use .env** or **Remove** option when saved in Jellydash. Existing `.env` settings keep working as a fallback; saving a channel in Jellydash overrides its `.env` values without modifying `.env`, and secrets stay on the server. Web Push still uses `.env` for its VAPID server keys, and enrolled browser devices appear at the bottom of **Settings > Notifications**.

You can also turn playback and request alerts on or off separately. Quiet Hours use Jellydash's timezone. Alerts skipped during that window stay skipped. You can allow Seerr requests through. Test notifications still send during Quiet Hours and ignore the destination choices for individual events.

If you prefer configuring channels in `.env`, recreate the app container after changing them with `docker compose up -d --force-recreate app`. If you run the separate SQLite file with `-f docker-compose.sqlite.yml`, keep that option in this command too. A plain container restart does not reload Compose environment values.

If you are upgrading an existing MariaDB install and still want to configure channels through `.env`, update its Compose file to include the notification variables, preserving your custom settings and overrides. The current `docker-compose.yml` forwards them to the app; older copies do not. The SQLite Compose setup reads `.env` through `env_file`. Custom Compose setups must also pass the chosen channel's variables to the app container.

Two things that apply to all channels:

- Set the **Public dashboard URL** under **Settings > Notifications** (or `APP_URL=https://your-dashboard.example.com` in `.env`) to include clickable dashboard links in Telegram, Pushover, Discord, ntfy and Gotify alerts. Web Push links use the dashboard that enrolled the browser.
- You can exclude users or libraries from triggering alerts (usually yourself) under **Settings > Tracking & Exclusions**.

You can test individual channels from Settings, or run this to test every configured channel from the command line:

```bash
docker compose exec app php bin/console.php push:test
```

### Telegram

1. Message [@BotFather](https://t.me/BotFather), send `/newbot` and answer its two questions. It gives you a bot token.
2. Open a chat with your new bot and send it any message (bots cannot message you first).
3. Visit `https://api.telegram.org/bot<YOUR_TOKEN>/getUpdates` in a browser and find `"chat":{"id":...}` in the response. That number is your chat ID.

```bash
TELEGRAM_BOT_TOKEN=123456789:your-token
TELEGRAM_CHAT_ID=your-chat-id
```

### Pushover

Your User Key is on the [pushover.net](https://pushover.net) dashboard. Then create an application there (call it Jellydash) to get an API token.

```bash
PUSHOVER_APP_TOKEN=your-app-token
PUSHOVER_USER_KEY=your-user-key
```

### Discord

Open **Server Settings > Integrations > Webhooks > New Webhook**, choose a channel and copy the webhook URL. No bot needed.

```bash
DISCORD_WEBHOOK_URL=https://discord.com/api/webhooks/...
```

### ntfy

Use your own [ntfy server](https://docs.ntfy.sh/) or `https://ntfy.sh`. Subscribe to the same server and topic in your ntfy client.

```bash
NTFY_URL=https://ntfy.example.com
NTFY_TOPIC=jellydash
NTFY_TOKEN=your-access-token
```

`NTFY_URL` is the server base URL, without the topic. `NTFY_TOPIC` accepts 1-64 letters, digits, underscores or hyphens; ntfy's reserved route names are not valid topics. An access token needs permission to publish to that topic. Leave `NTFY_TOKEN` empty only if the server allows anonymous publishing. Username/password authentication is not supported by this channel.

Use an access-controlled topic for viewing activity. A publishing token alone does not make a topic private: its read permissions must also restrict who can subscribe. Jellydash does not choose a server or topic for you.

### Gotify

Create an application in your [Gotify server](https://gotify.net/docs/) and copy its application token. Subscribe through the Gotify web interface or a compatible client.

```bash
GOTIFY_URL=https://gotify.example.com
GOTIFY_APP_TOKEN=your-application-token
```

`GOTIFY_URL` is the server base URL, without `/message`. Use an application token, not a client token. Alerts use priority 5 and plain text. Notification links open the dashboard on clients that support Gotify's click action.

Both channels support custom ports and base-path prefixes. Use the final service URL: Jellydash does not follow redirects. HTTPS certificates must be valid and trusted by the app container. Explicit HTTP URLs are allowed for trusted private networks, but messages and tokens then travel unencrypted.

For these two channels, Jellydash limits titles to 1,024 UTF-8 bytes and message text to 4,096 bytes, adding an ellipsis if shortened. This keeps ordinary alerts within ntfy's default text limits. A server can enforce lower limits or rate limits; failures appear in `var/log/app.log` without the token or message content. The test command reports server acceptance, so also check that the notification reaches your client.

### Web Push (browser and the installed app)

Web Push sends notifications to your browser or installed PWA through your browser's push service. Your dashboard must use HTTPS. Generate a keypair once:

```bash
docker compose exec app php bin/console.php push:vapid
```

Paste the two keys into `.env` and recreate the app container as described above. Then tap the bell in the app, allow notifications and check that the test notification arrives. Jellydash accepts browser subscriptions from the push services used by Firefox, Chromium browsers, Safari and Edge. Other endpoint hosts are rejected.

Web Push only supports the browser push services listed above. Jellydash verifies HTTPS certificates and does not follow redirects, but it does not pin DNS answers. Custom push endpoint hosts are not supported.

One installation stores up to 100 browser notification devices by default, with up to 10 per signed-in account. Set `PUSH_MAX_SUBSCRIPTIONS` or `PUSH_MAX_SUBSCRIPTIONS_PER_ACCOUNT` if you need different limits. Existing devices can refresh their subscription when a limit is full.

## Optional login

Login is off by default for trusted home networks. During first-run setup after connecting Jellyfin, you can keep Jellydash open or create your first owner account and turn login on right in the browser. You can also turn login on later and add accounts, change roles, reset passwords or sign out remembered browsers under **Settings > Accounts**. Every signed-in user can change their own password there.

If you prefer environment setup (or want to lock login on so it cannot be turned off from the browser), set this in `.env`:

```bash
AUTH_ENABLED=true
AUTH_ADMIN_USER=admin
AUTH_ADMIN_PASSWORD=pick-a-strong-one
```

The password needs at least 8 characters. If you set `AUTH_ENABLED=true` without the admin variables on a fresh database, the sign-in screen lets you create the first owner account once. You can also keep using `docker compose exec app php bin/console.php user:add` and `user:role`.

Owners and administrators manage global Settings, imports, History repair, CSV exports and server-wide notification tests. They can also see details of past interruptions in History collection. Regular users can read the dashboard and manage their own browser notification devices. Guests have read-only access.

Notification devices registered before account ownership was added stay paused while login is enabled until the same browser enrolls again. They continue working when login is disabled.

If an installation has no owner or administrator, use `docker compose exec app php bin/console.php user:role <username> 1` to promote an existing account explicitly, or add a new owner with `user:add` and role `1`. Use `push:devices` to review safe device metadata and `push:revoke <device-id>` to remove a legacy device. These commands do not print push endpoints or keys.

On the login page, **Keep me signed in** lets that browser restore your login for up to 90 days. The remembered login is renewed when you return and removed when you sign out or change your password.

Both supplied Compose setups keep ordinary sessions in a named volume, so later container recreations do not sign you out early. When you first adopt an updated Compose file, the new volume starts empty and you may need to sign in once. Sessions still expire after one hour idle or eight hours since login.

Resetting an account's password signs out its existing sessions and remembered browsers. After upgrading to session revocation support, existing sessions need to sign in once.

## Exclusions in Settings or the environment

Open **Settings > Tracking & Exclusions** to manage these options. When additional Jellyfin servers are connected, switch between servers above the Exclusions card to set per-server rules:

| Option | What it excludes | Environment fallback |
| --- | --- | --- |
| Monitoring | Selected users from Now Playing, History, Statistics, library playback summaries and CSV exports. New plays and history imports for those users are skipped. | `IGNORE_USERS` |
| Notifications | Playback alerts for selected users or libraries. Their activity is still recorded unless the user is also excluded from monitoring. | `PUSH_IGNORE_USERS`, `PUSH_IGNORE_LIBRARIES` |
| Statistics | Selected libraries from Trending, Most Watched and the title rankings in both recaps. Viewing totals and History remain visible. | `TRENDING_EXCLUDE_LIBRARIES` |

Environment values are comma-separated names, for example `IGNORE_USERS=Admin,Test`. Saved Settings values take priority over the environment, including an empty selection. To change a saved exclusion, use Settings. For Docker environment changes, recreate the app container so it receives the new values.

Monitoring exclusions preserve existing database rows. Removing an exclusion makes that earlier activity visible again; Jellydash cannot reconstruct activity it skipped while the user was excluded. Username matching is exact and case-insensitive. If you rename an account, update its exclusion. See [Monitoring exclusions](docs/MONITORING_EXCLUSIONS.md) for details.

Confirmed background theme songs and videos are excluded automatically. The history poller also checks older items and hides confirmed theme plays from History, Statistics and CSV exports while preserving the stored rows. Ordinary music stays monitored. See [Background theme media](docs/MONITORING_EXCLUSIONS.md#background-theme-media) for detection rules and limits.

To silence music alerts without hiding music activity, select the library under **Settings > Tracking & Exclusions** (Notifications). Library names match exactly, ignoring letter case. If Jellydash cannot identify a new play's library, it waits for that information before sending an alert. An unresolved play expires without an alert after 10 minutes.
For manually entered names or `PUSH_IGNORE_LIBRARIES`, put a library name containing a comma in double quotes.

Under **Settings > Tracking & Exclusions > Playback tracking**, set **Minimum viewing time** to hide brief playback checks from History, Statistics, Trending, Most Watched, library activity and CSV exports across all connected servers. The value is in seconds. Set it to 0 to keep every play visible. Try 60 or 120 seconds for encoding or HDR checks. The filter applies to all media, including music.

Plays stay in the database, so lowering the value makes them visible again. The cutoff uses sampled viewing time rather than playback position; paused time and skipped portions do not count as time watched. Older plays without measured viewing time remain visible. Live sessions and playback-start notifications are unchanged. Set the value to 0 before exporting if you want to include short plays in a backup.

## Exporting History

Apply your filters in **History** and choose **Export results (CSV)** to download every matching play across all pages. To pick filters separately and preview the count, open **Settings > Data & Media > Export CSV**. You can import the exported file back into Jellydash. See [History CSV format](docs/HISTORY_CSV.md) for format versions and compatibility details.

To restore that file, open **Settings > Data & Media > Import play history** and choose **Jellydash CSV**. Jellydash previews new and already-present plays before asking you to confirm. Imports are transactional, skip duplicates and never trigger playback notifications.

## Importing Playback Reporting history

Jellydash only records plays from the moment it starts. If you already used Playback Reporting on [Jellyfin](https://github.com/jellyfin/jellyfin-plugin-playbackreporting) or [Emby](https://github.com/faush01/playback_reporting), you can import that history.

The plugin backup is a TSV file with no header row. You can also provide `playback_reporting.db`, or import directly while the plugin API is available.

Open **Settings > Data & Media > Import play history** (or use **Import existing history** on an empty History page). Drop a TSV backup or `playback_reporting.db` (20 MB max) there. The file type is detected automatically. Jellydash counts the plays first, then asks you to confirm before writing anything. If the plugin is still installed, **Import from server plugin** appears too.

Jellydash looks up user names through the connected server's `/Users` API and media runtime through `/Items` (`RunTimeTicks`). As with live history, a play is marked finished once it reaches your configured completion threshold (90% by default). If the item no longer exists, runtime stays empty and the play is left unfinished.

`PlayDuration` is elapsed session time, not playback position. When an Emby backup includes `PauseDuration`, Jellydash subtracts that paused time from the watched total. Playback Reporting stores local dates without a time zone. Jellydash keeps the recorded time and uses its own configured time zone for daily and monthly reports. If a source server uses a different time zone, an imported play near midnight can appear on a different day from a live capture.

Each play is assigned to the item's current library using its file path. If the item is gone, Jellydash falls back to its media type, such as Movies for a Movie or TV Shows for an Episode.

Imported plays never trigger notifications. Re-importing skips duplicates, but can fill in missing runtime and replace a generic library label if the server is reachable the second time.

If you have ignored users configured, the import stops before writing a play whose user name cannot be resolved. Check the server connection and retry. With no ignored users, offline imports can still keep unnamed plays.

This compatibility only covers Playback Reporting imports from Emby. Jellydash is built and tested for Jellyfin; full Emby server support is not available.

## Good to know

- The CPU and RAM numbers in the sidebar come from the host the container runs on.
- iOS only supports Web Push for apps installed to the home screen, and only on iOS 16.4 or newer. That is an Apple rule, not mine 👀. Telegram and Pushover are other options for iPhone notifications.
- Brave blocks Web Push by default. It works after enabling "Use Google services for push messaging" in Brave's privacy settings.
- Edge hides Web Push permission prompts behind a small bell icon in the address bar ("quiet notification requests"). If enabling notifications keeps snapping back to off, allow notifications for the site there, and check that Windows itself allows notifications from Edge.
- Trending and Most Watched can exclude libraries you pick (Settings page). Useful for libraries full of temporary stuff.
- Monitoring exclusions match complete Jellyfin usernames without caring about letter case. They do not change notification exclusions.

## Support Jellydash

If you’d like Jellydash in your language or you’ve spotted a phrase that sounds odd, I’d like to hear from you. [How to help with translations](docs/TRANSLATIONS.md)

Jellydash is free and always will be. If you enjoy it and want to support its development, you can buy me a coffee.

[![Buy me a coffee](https://img.shields.io/badge/Buy_me_a_coffee-FFDD00?logo=buy-me-a-coffee&logoColor=000000)](https://www.buymeacoffee.com/themartz90)

## Credits

The previous Jellydash mascot, used in earlier releases, is based on a [jellyfish icon](https://www.flaticon.com/free-icon/jellyfish_2977310) by Magnific from [Flaticon](https://www.flaticon.com), modified for this project.

Interface icons come from [Tabler Icons](https://tabler.io/icons), used under its [MIT license](THIRD_PARTY_NOTICES.md).

Online poster recovery uses TMDB through Jellyfin. This application uses TMDB and the TMDB APIs but is not endorsed, certified, or otherwise approved by TMDB. The TMDB logo follows its [branding guidance](https://www.themoviedb.org/about/logos-attribution) and is not covered by Jellydash's MIT license.

The interface uses [Barlow](https://github.com/jpt/barlow), bundled locally under the [SIL Open Font License 1.1](public/assets/fonts/barlow/OFL.txt).

## License

The code is licensed under [MIT](LICENSE). The original mascot icon is covered by the Flaticon license above, not MIT. Third-party license notices are collected in [THIRD_PARTY_NOTICES.md](THIRD_PARTY_NOTICES.md).
