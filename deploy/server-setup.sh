#!/usr/bin/env bash
# Prepare a fresh Ubuntu LTS VPS for the Kule stack. Run once as root; safe to run again.
#
#   DEPLOY_SSH_PUBKEY="ssh-ed25519 AAAA... ci-deploy" bash server-setup.sh
#
# DEPLOY_SSH_PUBKEY is the public key GitHub Actions (and you) use to log in as "deploy".
# Password logins and root logins are switched off at the end, but only once that key is installed.
set -euo pipefail

[ "$(id -u)" -eq 0 ] || { echo "run as root" >&2; exit 1; }
: "${DEPLOY_SSH_PUBKEY:?set DEPLOY_SSH_PUBKEY to the public key the deploy user logs in with}"

export DEBIAN_FRONTEND=noninteractive

echo "== packages"
apt-get update -y
apt-get install -y ca-certificates curl gnupg ufw fail2ban unattended-upgrades rclone

echo "== docker (official repository)"
if ! command -v docker >/dev/null 2>&1; then
    install -m 0755 -d /etc/apt/keyrings
    curl -fsSL https://download.docker.com/linux/ubuntu/gpg -o /etc/apt/keyrings/docker.asc
    chmod a+r /etc/apt/keyrings/docker.asc
    # shellcheck source=/dev/null
    . /etc/os-release
    echo "deb [arch=$(dpkg --print-architecture) signed-by=/etc/apt/keyrings/docker.asc] https://download.docker.com/linux/ubuntu ${UBUNTU_CODENAME:-$VERSION_CODENAME} stable" \
        > /etc/apt/sources.list.d/docker.list
    if apt-get update -y && apt-get install -y docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin; then
        :
    else
        # Docker's repository may not have this Ubuntu release yet: use Ubuntu's own packages.
        echo "Docker repository unusable here, falling back to Ubuntu packages"
        rm -f /etc/apt/sources.list.d/docker.list
        apt-get update -y
        apt-get install -y docker.io docker-compose-v2 docker-buildx
    fi
fi
# Keep container logs from filling the disk.
cat > /etc/docker/daemon.json <<'JSON'
{ "log-driver": "json-file", "log-opts": { "max-size": "10m", "max-file": "3" } }
JSON
systemctl enable --now docker
systemctl restart docker

echo "== deploy user"
id deploy >/dev/null 2>&1 || adduser --disabled-password --gecos "" deploy
usermod -aG docker deploy
# deploy is in the docker group (root-equivalent already); passwordless sudo lets it administer
# the box once root logins are off. It has no password, so it can only be used through its key.
echo 'deploy ALL=(ALL) NOPASSWD:ALL' > /etc/sudoers.d/90-kule-deploy
chmod 440 /etc/sudoers.d/90-kule-deploy
visudo -cf /etc/sudoers.d/90-kule-deploy
install -d -m 700 -o deploy -g deploy /home/deploy/.ssh
touch /home/deploy/.ssh/authorized_keys
grep -qxF "$DEPLOY_SSH_PUBKEY" /home/deploy/.ssh/authorized_keys || echo "$DEPLOY_SSH_PUBKEY" >> /home/deploy/.ssh/authorized_keys
chown deploy:deploy /home/deploy/.ssh/authorized_keys
chmod 600 /home/deploy/.ssh/authorized_keys

echo "== directories"
install -d -m 750 -o deploy -g deploy /opt/kule
install -d -m 750 -o deploy -g deploy /var/backups/kule
touch /var/log/kule-backup.log
chown deploy:deploy /var/log/kule-backup.log

echo "== swap (2 GB)"
if ! swapon --show=NAME --noheadings | grep -q .; then
    fallocate -l 2G /swapfile
    chmod 600 /swapfile
    mkswap /swapfile
    swapon /swapfile
    grep -q '^/swapfile' /etc/fstab || echo '/swapfile none swap sw 0 0' >> /etc/fstab
    echo 'vm.swappiness=10' > /etc/sysctl.d/99-kule-swap.conf
    sysctl --system >/dev/null
fi

echo "== firewall"
ufw default deny incoming
ufw default allow outgoing
ufw allow 22/tcp
ufw allow 80/tcp
ufw allow 443/tcp
ufw allow 443/udp
ufw --force enable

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

echo "== fail2ban + automatic security updates"
systemctl enable --now fail2ban
dpkg-reconfigure -f noninteractive unattended-upgrades

echo "== ssh hardening"
# Only once the deploy key is in place, so this cannot lock everyone out.
if [ -s /home/deploy/.ssh/authorized_keys ]; then
    # sshd uses the FIRST value it reads, files in alphabetical order: this one must sort before
    # cloud-init's 50-cloud-init.conf (which sets PasswordAuthentication yes).
    rm -f /etc/ssh/sshd_config.d/99-kule.conf
    cat > /etc/ssh/sshd_config.d/00-kule.conf <<'SSH'
PasswordAuthentication no
KbdInteractiveAuthentication no
PermitRootLogin no
SSH
    sshd -t
    systemctl reload ssh || systemctl reload sshd
fi

cat <<'NEXT'

Server is ready. Next, as the deploy user:
  1. docker login ghcr.io          (a personal access token with read:packages, unless the images are public)
  2. copy compose.prod.yaml and Caddyfile to /opt/kule, create /opt/kule/.env and /opt/kule/web.env (chmod 600)
  3. install the backup cron:  sudo cp cron.d/kule-backup /etc/cron.d/kule-backup
  4. rclone config             (the BACKUP_REMOTE named in .env)
Test the login as deploy in a second terminal BEFORE closing this session.
NEXT
