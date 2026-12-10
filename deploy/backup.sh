#!/usr/bin/env bash
# Nightly Postgres backup: dump, check it, copy it off the server, then prune.
# Any failure exits non-zero and nothing is pruned. Run from cron as the deploy user (see cron.d/kule-backup).
#
# Reads from /opt/kule/.env: DB_USERNAME, DB_DATABASE, BACKUP_REMOTE (an rclone remote path, e.g. storagebox:kule-backups),
# and optionally BACKUP_HEARTBEAT_URL (a Kule heartbeat monitor).
# Overrides for tests: KULE_DIR, COMPOSE_FILE, BACKUP_DIR, RCLONE, RETENTION_DAYS.
set -euo pipefail

KULE_DIR=${KULE_DIR:-/opt/kule}
COMPOSE_FILE=${COMPOSE_FILE:-compose.prod.yaml}
BACKUP_DIR=${BACKUP_DIR:-/var/backups/kule}
RCLONE=${RCLONE:-rclone}
RETENTION_DAYS=${RETENTION_DAYS:-14}

BACKUP_HEARTBEAT_URL=${BACKUP_HEARTBEAT_URL:-}

log() { logger -t kule-backup -- "$*" 2>/dev/null || true; echo "$(date -u +%FT%TZ) $*"; }
# Reports to Kule's heartbeat monitor ("/start", "/fail", or "" for success). A failed ping must
# never fail the backup: a missing success ping already raises the alert when the grace runs out.
heartbeat() {
  [ -n "$BACKUP_HEARTBEAT_URL" ] || return 0
  curl -fsS -m 10 --retry 3 -o /dev/null "$BACKUP_HEARTBEAT_URL$1" || log "warning: heartbeat ping $1 failed"
}
fail() { log "FAILED: $*"; heartbeat /fail; exit 1; }

cd "$KULE_DIR"

# Read single keys instead of sourcing .env, which may hold values a shell cannot parse.
env_value() { grep -E "^$1=" .env | tail -n 1 | cut -d= -f2- | sed -e 's/^"//' -e 's/"$//'; }

DB_USERNAME=$(env_value DB_USERNAME)
DB_DATABASE=$(env_value DB_DATABASE)
BACKUP_REMOTE=${BACKUP_REMOTE:-$(env_value BACKUP_REMOTE)}
# Optional, so a missing key must not stop the script (grep exits 1 under pipefail).
BACKUP_HEARTBEAT_URL=${BACKUP_HEARTBEAT_URL:-$(env_value BACKUP_HEARTBEAT_URL || true)}
heartbeat /start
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
heartbeat ""
