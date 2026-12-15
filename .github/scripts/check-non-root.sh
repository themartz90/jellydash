#!/usr/bin/env bash
set -euo pipefail

fixture=$(mktemp -d)
container=
cleanup() {
  if [ -n "$container" ]; then
    docker rm --force "$container" >/dev/null
  fi
  rm -rf "$fixture"
}
trap cleanup EXIT

identity="$EUID:$(id -g)"
if [ "$EUID" = 0 ]; then
  identity=12345:12346
fi
mounts=()
for path in cache var/cache var/data var/log var/sessions public/uploads; do
  mkdir -p "$fixture/$path"
  if [ "$EUID" = 0 ]; then
    chown "$identity" "$fixture/$path"
  fi
  mounts+=(--volume "$fixture/$path:/var/www/html/$path")
done

container=$(docker run --detach --network none --user "$identity" "${mounts[@]}" \
  --env DB_DRIVER=sqlite3 --env DB_NAME=/var/www/html/var/data/jellydash.sqlite \
  --env AUTH_ENABLED=true --env AUTH_ADMIN_USER=ci-owner --env AUTH_ADMIN_PASSWORD=ci-password-123 \
  jellydash:ci)

ready=false
for _ in {1..30}; do
  if [ "$(docker inspect --format '{{.State.Running}}' "$container")" != true ]; then
    break
  fi
  if docker exec "$container" curl -fs http://127.0.0.1/login | grep -F 'name="csrf_token"' >/dev/null &&
    docker exec "$container" ps -eo uid=,gid=,args= | awk -v owner="$identity" \
      '$1 ":" $2 == owner && /console\.php history:watch/ { found=1 } END { exit !found }'; then
    ready=true
    break
  fi
  sleep 1
done
if [ "$ready" != true ]; then
  docker logs "$container"
  exit 1
fi
docker exec "$container" php -r '
  $db = new SQLite3(getenv("DB_NAME"), SQLITE3_OPEN_READONLY);
  exit($db->querySingle("SELECT username FROM users") === "ci-owner" ? 0 : 1);
'
for path in var/data/jellydash.sqlite public/uploads/images; do
  test "$(stat -c '%u:%g' "$fixture/$path")" = "$identity"
done

# Fail before starting workers when a bind mount is read-only.
if output=$(docker run --rm --network none --user "$identity" \
  --volume "$fixture/cache:/var/www/html/cache:ro" jellydash:ci true 2>&1); then
  exit 1
fi
grep -Fq "/var/www/html/cache must be readable and writable by $identity" <<< "$output"
