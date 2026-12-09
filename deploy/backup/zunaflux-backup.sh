#!/usr/bin/env sh
# Consistent backup of the Zunaflux database (and local media, if any), with rotation.
#
# Configuration (environment, e.g. EnvironmentFile= of the systemd unit):
#   ZUNAFLUX_BACKUP_DIR        destination directory (default: /var/backups/zunaflux), created with mode 0700
#   ZUNAFLUX_BACKUP_KEEP_DAYS  days of backups to keep (default: 14)
#   ZUNAFLUX_BACKUP_DB_CONFIG  mariadb option file holding [client] user/password/host and the database
#                              name in ZUNAFLUX_BACKUP_DB_NAME. It must not be world-readable; the
#                              password is never put on the command line nor logged.
#   ZUNAFLUX_BACKUP_DB_NAME    database to dump (required)
#   ZUNAFLUX_BACKUP_MEDIA_DIR  directory of local media to archive (optional; skipped when absent)
#
# Not covered: .env.local, the VAPID pair and ZUNAFLUX_MASTODON_TOKEN_KEY. Keep those with the backup
# through your usual secret management (see docs/SYNTHESE.md).
set -eu
umask 077

dir="${ZUNAFLUX_BACKUP_DIR:-/var/backups/zunaflux}"
keep="${ZUNAFLUX_BACKUP_KEEP_DAYS:-14}"
config="${ZUNAFLUX_BACKUP_DB_CONFIG:?ZUNAFLUX_BACKUP_DB_CONFIG is required}"
name="${ZUNAFLUX_BACKUP_DB_NAME:?ZUNAFLUX_BACKUP_DB_NAME is required}"
media="${ZUNAFLUX_BACKUP_MEDIA_DIR:-}"

log() {
    printf '%s %s\n' "$(date -u +%FT%TZ)" "$*" >&2
}

case "$keep" in
    ''|*[!0-9]*) log 'ZUNAFLUX_BACKUP_KEEP_DAYS must be a positive integer.'; exit 64 ;;
esac
[ "$keep" -ge 1 ] || { log 'ZUNAFLUX_BACKUP_KEEP_DAYS must be a positive integer.'; exit 64; }
[ -r "$config" ] || { log 'The database option file is not readable.'; exit 66; }

mkdir -p "$dir"
chmod 700 "$dir"
stamp="$(date -u +%Y%m%dT%H%M%SZ)"
target="$dir/zunaflux-$stamp.sql.gz"
raw="$dir/.zunaflux-$stamp.sql.partial"
partial="$target.partial"
trap 'rm -f "$raw" "$partial"' EXIT

# Two steps rather than a pipeline: in a pipeline only the status of gzip is visible,
# so a failed dump would be archived as if it had succeeded.
# The option file must come first on the command line.
mariadb-dump --defaults-extra-file="$config" --single-transaction --routines --events "$name" > "$raw"
[ -s "$raw" ] || { log 'The database dump is empty.'; exit 1; }
gzip -9 < "$raw" > "$partial"
gzip -t "$partial"
rm -f "$raw"
mv "$partial" "$target"
log "Database dump written: $target"

if [ -n "$media" ] && [ -d "$media" ]; then
    archive="$dir/zunaflux-media-$stamp.tar.gz"
    tar -czf "$archive" -C "$media" .
    log "Media archive written: $archive"
fi

find "$dir" -maxdepth 1 -type f \( -name 'zunaflux-*.sql.gz' -o -name 'zunaflux-media-*.tar.gz' \) -mtime "+$keep" -delete
log "Backups older than $keep days removed."
