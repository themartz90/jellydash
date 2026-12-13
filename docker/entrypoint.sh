#!/bin/sh
set -eu

# One-off console commands (for example `docker compose run --rm app php bin/console.php ...`)
# must not clear the live Twig cache, seed auth, or spawn background workers.
is_console=0
console_cmd=""
if [ "${1:-}" = "php" ] \
    && { [ "${2:-}" = "bin/console.php" ] || [ "${2:-}" = "./bin/console.php" ] || [ "${2:-}" = "/var/www/html/bin/console.php" ]; }; then
    is_console=1
    console_cmd="${3:-}"
elif [ "${1:-}" = "bin/console.php" ] || [ "${1:-}" = "./bin/console.php" ] || [ "${1:-}" = "/var/www/html/bin/console.php" ]; then
    is_console=1
    console_cmd="${2:-}"
fi

if [ "$is_console" = "1" ]; then
    # A MariaDB-to-SQLite migration runs from a one-off container after the normal
    # app has stopped. Do not touch runtime directories, seed auth, or start any
    # background workers: the migration must only read from the MariaDB source.
    if [ "$console_cmd" = "database:migrate-to-sqlite" ]; then
        exec "$@"
    fi

    if [ "$(id -u)" = "0" ]; then
        for dir in /var/www/html/var/cache /var/www/html/var/data /var/www/html/var/log; do
            mkdir -p "$dir"
            gosu www-data test -w "$dir" || chown www-data:www-data "$dir"
        done
        exec gosu www-data "$@"
    fi
    exec "$@"
fi

mkdir -p /var/www/html/cache \
    /var/www/html/var/cache \
    /var/www/html/var/data \
    /var/www/html/var/log \
    /var/www/html/var/sessions \
    /var/www/html/public/uploads \
    /var/www/html/public/uploads/images

chown -R www-data:www-data \
    /var/www/html/cache \
    /var/www/html/var/cache \
    /var/www/html/var/data \
    /var/www/html/var/log \
    /var/www/html/var/sessions \
    /var/www/html/public/uploads

# Clear compiled Twig templates on start so a deploy's template changes actually
# take effect. Production runs Twig with auto_reload off and the cache dir is a
# persistent volume, so stale compiled templates would otherwise survive the
# rebuild. Only the hashed subdirectories are removed (keeps .htaccess/.gitkeep).
find /var/www/html/cache -mindepth 1 -maxdepth 1 -type d -exec rm -rf {} + 2>/dev/null || true

# Optional auth: seed the initial admin when configured. Idempotent: an
# existing user is never touched, so in-app password changes survive restarts.
if [ -n "${AUTH_ADMIN_USER:-}" ] && [ -n "${AUTH_ADMIN_PASSWORD:-}" ]; then
    gosu www-data php /var/www/html/bin/console.php user:ensure || true
fi

# Resolve the same boolean and interval rules used by the status page. This
# also prevents invalid or zero sleep values from stopping or spinning workers.
worker_config="$(php /var/www/html/bin/worker-config.php)"
read -r workers_enabled POLL_INTERVAL LIBRARIES_CACHE_TTL SEERR_POLL_INTERVAL DOWNLOADS_POLL_INTERVAL <<EOF
$worker_config
EOF

# Each worker runs detached alongside the web server. A failed run never stops
# its loop.
if [ "$workers_enabled" = "1" ]; then
    echo "[entrypoint] starting background workers (history every ${POLL_INTERVAL}s, libraries every ${LIBRARIES_CACHE_TTL}s, jellyseerr every ${SEERR_POLL_INTERVAL}s)"

    # Records currently-playing sessions so history logs even when nobody has
    # the dashboard open.
    (
        while true; do
            gosu www-data php /var/www/html/bin/console.php history:watch || true
            sleep "${POLL_INTERVAL}"
        done
    ) &

    # Retain historical posters and expire temporary external poster data inside
    # one persistent worker so idle containers avoid repeated PHP process boots.
    (
        while true; do
            gosu www-data php /var/www/html/bin/console.php artwork:watch || true
            sleep 30
        done
    ) &

    # Keeps the library overview cache warm so the Libraries page never triggers
    # a cold scan inside a visitor's request.
    (
        while true; do
            gosu www-data php /var/www/html/bin/console.php libraries:warm || true
            sleep "${LIBRARIES_CACHE_TTL}"
        done
    ) &

    # Mirrors Jellyseerr requests and pushes an alert when a new one appears.
    # Skip spawning the loop unless Jellyseerr is configured via env or .env.
    if { [ -n "${JELLYSEER_URL:-}" ] && [ -n "${JELLYSEER_API_TOKEN:-}" ]; } || [ -f /var/www/html/.env ]; then
        (
            while true; do
                gosu www-data php /var/www/html/bin/console.php seerr:poll || true
                sleep "${SEERR_POLL_INTERVAL}"
            done
        ) &
    fi

    # Reads enabled download clients into the local monitor cache inside a
    # persistent loop that slows down when no download clients are active.
    (
        while true; do
            gosu www-data php /var/www/html/bin/console.php downloads:watch || true
            sleep "${DOWNLOADS_POLL_INTERVAL}"
        done
    ) &
else
    # Expiring external data is local maintenance and also runs when polling is off.
    (
        while true; do
            gosu www-data php /var/www/html/bin/console.php artwork:expire --watch || true
            sleep 60
        done
    ) &
    echo "[entrypoint] network polling disabled (POLLER_ENABLED is false or invalid); local poster expiry remains active"
fi

exec "$@"
