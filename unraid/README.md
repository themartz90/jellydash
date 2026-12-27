# Jellydash on Unraid

This template installs the Jellydash Docker image with SQLite, so it runs as one container. It is intended for a new installation. If Jellydash already runs through Docker Compose on your Unraid server, keep using that setup. Installing this template does not move your existing database or settings.

## Before you install

With the 2.0.1 image or an earlier release, enter **Jellyfin URL** and **Jellyfin API key** in the Unraid template before starting the container.

With v2.1.0 or later, start Jellydash, open its web interface and connect Jellyfin using its URL and an API key created under **Dashboard > API Keys**. Use an address Jellydash can reach from its container, such as your server's LAN IP and Jellyfin port. `localhost` inside the container points back to Jellydash. You can also enter the URL and key in the template as environment settings. A connection saved in Jellydash takes precedence, and Settings can restore the environment values. Saved keys are stored in the Jellydash database.

If Jellydash should open Jellyfin through a different browser-facing address, set **Browser URL** in the connection form or **Jellyfin link URL** in the template. This is optional and can include a reverse-proxy base path, such as `https://media.example.com/jellyfin`. Leave it empty to use **Jellyfin URL**. Do not add `/web`.

Set **Timezone** to your IANA timezone, such as `Europe/Prague`, so History and Statistics use your local date boundaries. The default is UTC.

The template stores the SQLite database and runtime files in `/mnt/user/appdata/jellydash/var`, and uploads in `/mnt/user/appdata/jellydash/uploads`. You can change those host paths during installation. Keep both paths on persistent storage and include them in your backups. The database file is inside `var/data`.

Jellydash listens on container port 80. The template maps it to host port 8080 by default. Change the host port if 8080 is already in use, then open Jellydash from its WebUI link.

## Optional login

Login is off by default. After connecting Jellyfin during first-run setup, you can either keep Jellydash open on your home network or create the first owner account and turn login on in the browser. You can also turn login on later and manage accounts under **Settings > Accounts**.

If you prefer environment setup, set `AUTH_ENABLED=true` and enter an initial admin username and password in the template's advanced settings. An explicit `AUTH_ENABLED=true` keeps login locked on even if someone changes settings in the browser. You can manage accounts and passwords inside Jellydash afterward.

If you make Jellydash reachable from outside your trusted network, read the [optional login guidance](https://github.com/themartz90/jellydash#optional-login) first.

## Updates and support

The template uses `ghcr.io/themartz90/jellydash:latest`. Unraid's normal container update action pulls new releases. Keep the appdata and uploads paths mapped when updating.

To add Jellyseerr, create an API key under **Settings > General > API Key** in Jellyseerr. Add two variables to the Jellydash container. Set `JELLYSEER_URL` to the Jellyseerr address the container can reach and `JELLYSEER_API_TOKEN` to the key. Apply the changes to restart the container. The Jellyseerr page then appears in the menu.

For notification channels or a MariaDB setup, see the [main Jellydash README](https://github.com/themartz90/jellydash#readme). Ask for help in [Jellydash Discussions](https://github.com/themartz90/jellydash/discussions).

The previous Jellydash mascot, used in earlier releases, is based on a [jellyfish icon](https://www.flaticon.com/free-icon/jellyfish_2977310) by Magnific from [Flaticon](https://www.flaticon.com), modified for this project. The code is MIT licensed; the previous mascot artwork is covered by its separate Flaticon license.
