#!/usr/bin/env bash
# Smoke test for the browser runner.
#
#   1. A public page loads in headless Chromium.
#   2. The cloud metadata address is refused by the runner's network guard.
#
# Run it wherever the runner is reachable:
#
#   ./deploy/smoke-browser-runner.sh                                  # local compose stack
#   BROWSER_RUNNER_URL=http://localhost:8085 BROWSER_RUNNER_TOKEN=... ./deploy/smoke-browser-runner.sh
#   ssh deploy@<vps> 'BROWSER_RUNNER_URL=http://localhost:8085 BROWSER_RUNNER_TOKEN=... kule-browser-runner-smoke'
#
# Exits non-zero (and says why) when either assertion fails.
set -euo pipefail

RUNNER_URL="${BROWSER_RUNNER_URL:-http://localhost:8085}"
RUNNER_TOKEN="${BROWSER_RUNNER_TOKEN:-dev-token}"
# Any stable public page works; example.com answers fast and rarely changes.
PUBLIC_PAGE="${BROWSER_PUBLIC_PAGE:-https://example.com}"

run() {
    curl -fsS --max-time 90 --retry 3 --retry-connrefused -X POST "$RUNNER_URL/run" \
        -H "Authorization: Bearer $RUNNER_TOKEN" \
        -H "Content-Type: application/json" \
        -d "$1"
}

echo "browser runner smoke test against $RUNNER_URL"

echo "1/2 A public page loads"
if ! public="$(run "{\"steps\":[{\"type\":\"goto\",\"name\":\"Open\",\"url\":\"$PUBLIC_PAGE\"}],\"timeoutMs\":60000}")"; then
    echo "FAIL: cannot reach the browser runner at $RUNNER_URL" >&2
    exit 1
fi

if ! grep -q '"ok":true' <<<"$public"; then
    echo "FAIL: the public page did not load: $public" >&2
    exit 1
fi
echo "   ok"

echo "2/2 The cloud metadata address is refused"
blocked="$(run '{"steps":[{"type":"goto","name":"Metadata","url":"http://169.254.169.254/"}],"timeoutMs":60000}')"

if ! grep -q '"ok":false' <<<"$blocked" \
    || ! grep -q '"failedStep":0' <<<"$blocked" \
    || ! grep -qi 'private address' <<<"$blocked"; then
    echo "FAIL: the metadata address was not blocked: $blocked" >&2
    exit 1
fi
echo "   ok"

echo "passed"
