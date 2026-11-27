#!/usr/bin/env bash
# Install the browser runner's egress guard on a server that already runs the Kule stack.
# Run once as root before the browser runner is started; safe to run again.
#
#   sudo bash deploy/install-browser-runner-firewall.sh
#
# server-setup.sh runs this too, so a fresh server gets it without a second step.
set -euo pipefail

[ "$(id -u)" -eq 0 ] || { echo "run as root" >&2; exit 1; }

echo "== browser runner egress guard (DOCKER-USER)"
# Browser monitors walk customer-supplied pages. The runner refuses private,
# loopback, link-local and metadata addresses itself (netGuard, on every
# request); these host rules are the second, independent layer: even a
# bypassed or compromised runner cannot reach anything off the public
# internet. They match the runner's fixed address on the compose network
# (KULE_RUNNER_IP, 172.28.0.20 by default) so no other container is affected.
# A oneshot unit reapplies them whenever Docker starts, since DOCKER-USER
# rules do not survive a reboot on their own.
install -d -m 755 /usr/local/sbin
cat > /usr/local/sbin/kule-browser-runner-firewall <<'GUARD'
#!/usr/bin/env bash
# Deny the browser runner's egress to non-public IPv4 ranges. Idempotent.
set -euo pipefail

RUNNER_IP="${KULE_RUNNER_IP:-172.28.0.20}"
CHAIN=KULE-BROWSER-RUNNER-EGRESS

iptables -N "$CHAIN" 2>/dev/null || true
iptables -F "$CHAIN"
for cidr in 0.0.0.0/8 10.0.0.0/8 100.64.0.0/10 127.0.0.0/8 169.254.0.0/16 \
           172.16.0.0/12 192.0.0.0/24 192.0.2.0/24 192.168.0.0/16 \
           198.18.0.0/15 198.51.100.0/24 203.0.113.0/24 224.0.0.0/4 240.0.0.0/4; do
    iptables -A "$CHAIN" -d "$cidr" -j DROP
done
# Nothing on the compose network either: the API talks TO the runner, never
# the other way around.
iptables -A "$CHAIN" -d 172.28.0.0/16 -j DROP
iptables -A "$CHAIN" -j RETURN

iptables -C DOCKER-USER -s "$RUNNER_IP" -j "$CHAIN" 2>/dev/null \
    || iptables -I DOCKER-USER -s "$RUNNER_IP" -j "$CHAIN"
GUARD
chmod 750 /usr/local/sbin/kule-browser-runner-firewall
cat > /etc/systemd/system/kule-browser-runner-firewall.service <<'UNIT'
[Unit]
Description=Kule browser runner egress guard (DOCKER-USER)
After=docker.service
BindsTo=docker.service

[Service]
Type=oneshot
ExecStart=/usr/local/sbin/kule-browser-runner-firewall
RemainAfterExit=yes

[Install]
WantedBy=multi-user.target
UNIT
systemctl daemon-reload
systemctl enable --now kule-browser-runner-firewall.service 2>/dev/null \
    || echo "   (firewall unit starts once Docker is running)"
