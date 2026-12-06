#!/bin/sh
# Container entrypoint: prepare writable state and configuration, then hand off
# to Apache.
#
# The instance settings themselves are applied by docker/bootstrap.php, which
# runs as the web user so every file it creates has the right ownership.

set -eu

APP_DIR=/var/www/html
DATA_DIR="$APP_DIR/data"
INI=/etc/php84/conf.d/99-mastodon-bot.ini

log() { printf '[entrypoint] %s\n' "$*"; }

# --- PHP limits exposed as environment variables -----------------------------

if [ -w "$INI" ]; then
    sed -i \
        -e "s|^memory_limit *=.*|memory_limit = ${PHP_MEMORY_LIMIT:-128M}|" \
        -e "s|^upload_max_filesize *=.*|upload_max_filesize = ${PHP_UPLOAD_MAX_FILESIZE:-40M}|" \
        -e "s|^post_max_size *=.*|post_max_size = ${PHP_UPLOAD_MAX_FILESIZE:-40M}|" \
        "$INI"
fi

# --- writable state ----------------------------------------------------------

mkdir -p "$DATA_DIR" \
         "$APP_DIR/uploads/media" \
         "$APP_DIR/uploads/avatars" \
         "$APP_DIR/uploads/headers"

# Named volumes mount root-owned on first run; the web user must own them.
chown -R apache:apache "$DATA_DIR" "$APP_DIR/uploads"
chmod 750 "$DATA_DIR"
chmod 755 "$APP_DIR/uploads"

# --- migrations and instance settings ----------------------------------------

if ! su -s /bin/sh apache -c "cd '$APP_DIR' && php docker/bootstrap.php"; then
    log "ERROR: bootstrap failed; refusing to start"
    exit 1
fi

# Keep Apache's ServerName aligned with the configured domain so that redirects
# and self-referential URLs use the right host.
if [ -n "${DOMAIN_NAME:-}" ]; then
    printf 'ServerName %s\n' "$DOMAIN_NAME" > /etc/apache2/conf.d/servername.conf
fi

# --- delivery queue drainer ---------------------------------------------------
# No cron in the image, so the drainer runs as a background loop for as long as
# the container lives. It exits immediately when the queue is empty, and its
# lock slots cap how many runs overlap (Settings: parallel delivery workers).
# An idle run costs one PHP start and one query, so poll often: new posts reach
# followers within QUEUE_INTERVAL seconds instead of waiting up to a minute.

case "${QUEUE_INTERVAL:-5}" in
    ''|*[!0-9]*|0) QUEUE_INTERVAL=5 ;;
esac

(
    while true; do
        sleep "${QUEUE_INTERVAL:-5}"
        su -s /bin/sh apache -c "cd '$APP_DIR' && php bin/queue.php" || true
    done
) &

log "starting: $*"
exec "$@"
