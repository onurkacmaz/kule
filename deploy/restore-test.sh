#!/usr/bin/env bash
# Prove a backup restores: load it into a scratch database, print the biggest tables, drop the scratch database.
# Usage: restore-test.sh /var/backups/kule/kule-20261120-030000.dump
# Overrides for tests: KULE_DIR, COMPOSE_FILE.
set -euo pipefail

dump=${1:?usage: restore-test.sh <dump file>}
[ -s "$dump" ] || { echo "no such dump: $dump" >&2; exit 1; }

KULE_DIR=${KULE_DIR:-/opt/kule}
COMPOSE_FILE=${COMPOSE_FILE:-compose.prod.yaml}
cd "$KULE_DIR"

env_value() { grep -E "^$1=" .env | tail -n 1 | cut -d= -f2- | sed -e 's/^"//' -e 's/"$//'; }
DB_USERNAME=$(env_value DB_USERNAME)
DB_DATABASE=$(env_value DB_DATABASE)

dc() { docker compose -f "$COMPOSE_FILE" "$@"; }
psql_admin() { dc exec -T postgres psql -v ON_ERROR_STOP=1 -U "$DB_USERNAME" -d "$DB_DATABASE" "$@"; }

scratch="restore_test_$(date -u +%Y%m%d%H%M%S)"
trap 'psql_admin -c "DROP DATABASE IF EXISTS \"'"$scratch"'\"" > /dev/null 2>&1 || true' EXIT

psql_admin -c "CREATE DATABASE \"$scratch\"" > /dev/null
dc exec -T postgres pg_restore -U "$DB_USERNAME" -d "$scratch" --no-owner --exit-on-error < "$dump"
dc exec -T postgres psql -v ON_ERROR_STOP=1 -U "$DB_USERNAME" -d "$scratch" -c "ANALYZE" > /dev/null

echo "Restored $dump into $scratch. Largest tables:"
dc exec -T postgres psql -U "$DB_USERNAME" -d "$scratch" -c \
  "SELECT relname AS table, n_live_tup AS rows FROM pg_stat_user_tables ORDER BY n_live_tup DESC, relname LIMIT 8"
echo "OK"
