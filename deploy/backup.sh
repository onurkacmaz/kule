#!/usr/bin/env bash
# Nightly Postgres backup: dump, check it, copy it off the server, then prune.
# Any failure exits non-zero and nothing is pruned. Run from cron as the deploy user (see cron.d/kule-backup).
#
# Reads from /opt/kule/.env: DB_USERNAME, DB_DATABASE, BACKUP_REMOTE (an rclone remote path, e.g. storagebox:kule-backups).
# Overrides for tests: KULE_DIR, COMPOSE_FILE, BACKUP_DIR, RCLONE, RETENTION_DAYS.
set -euo pipefail

KULE_DIR=${KULE_DIR:-/opt/kule}
COMPOSE_FILE=${COMPOSE_FILE:-compose.prod.yaml}
BACKUP_DIR=${BACKUP_DIR:-/var/backups/kule}
RCLONE=${RCLONE:-rclone}
RETENTION_DAYS=${RETENTION_DAYS:-14}

log() { logger -t kule-backup -- "$*" 2>/dev/null || true; echo "$(date -u +%FT%TZ) $*"; }
fail() { log "FAILED: $*"; exit 1; }

cd "$KULE_DIR"

# Read single keys instead of sourcing .env, which may hold values a shell cannot parse.
env_value() { grep -E "^$1=" .env | tail -n 1 | cut -d= -f2- | sed -e 's/^"//' -e 's/"$//'; }

DB_USERNAME=$(env_value DB_USERNAME)
DB_DATABASE=$(env_value DB_DATABASE)
BACKUP_REMOTE=${BACKUP_REMOTE:-$(env_value BACKUP_REMOTE)}
[ -n "$DB_USERNAME" ] && [ -n "$DB_DATABASE" ] || fail "DB_USERNAME / DB_DATABASE missing in .env"
[ -n "$BACKUP_REMOTE" ] || fail "BACKUP_REMOTE missing"

dc() { docker compose -f "$COMPOSE_FILE" "$@"; }

mkdir -p "$BACKUP_DIR"
name="kule-$(date -u +%Y%m%d-%H%M%S).dump"
partial="$BACKUP_DIR/$name.part"
trap 'rm -f "$partial"' EXIT

dc exec -T postgres pg_dump -U "$DB_USERNAME" -d "$DB_DATABASE" -Fc > "$partial" || fail "pg_dump"
[ -s "$partial" ] || fail "dump is empty"
dc exec -T postgres pg_restore --list < "$partial" > /dev/null || fail "dump is not readable by pg_restore"

mv "$partial" "$BACKUP_DIR/$name"
log "dumped $name ($(wc -c < "$BACKUP_DIR/$name") bytes)"

"$RCLONE" copyto "$BACKUP_DIR/$name" "$BACKUP_REMOTE/$name" || fail "upload to $BACKUP_REMOTE"
log "uploaded $name"

# Only after a successful upload: prune old copies, remote and local.
"$RCLONE" delete "$BACKUP_REMOTE" --min-age "${RETENTION_DAYS}d" || log "warning: remote prune failed"
find "$BACKUP_DIR" -name 'kule-*.dump' -mtime +3 -delete || log "warning: local prune failed"

log "done"
