#!/usr/bin/env bash
#
# One-time setup of a fresh Ubuntu 24.04 server for the CMS (demo or
# production). Installs and configures everything in docs/deployment.md
# §1 and §3.1–3.2; the app itself is installed afterwards with deploy.sh.
#
# Usage, as root (or with sudo) on the new server:
#
#   scp deploy/server-setup.sh root@<server-ip>:     (from your computer; the repo is private)
#   ssh root@<server-ip> 'sed -i "s/\r$//" server-setup.sh && bash server-setup.sh'
#
# Set REPO=... to use another repository, TIMEZONE=... for another timezone.
#
# Safe to run again: existing passwords, keys and settings are kept.
# Generated passwords are written to /root/cms-credentials.txt (root only).

set -euo pipefail

PHP=8.4
NODE_MAJOR=22
APP_DIR=/var/www/cms
DEPLOY_HOME=/var/www
CREDENTIALS=/root/cms-credentials.txt
TIMEZONE=${TIMEZONE:-Asia/Jakarta}
REPO=${REPO:-git@github.com:aknbrp-collab/cms-2.git}

step() { printf '\n\033[1;34m==> %s\033[0m\n' "$*"; }
warn() { printf '\033[1;33m!! %s\033[0m\n' "$*"; }

if [[ $EUID -ne 0 ]]; then
    echo "Run as root: sudo bash $0" >&2
    exit 1
fi

if ! grep -q 'VERSION_ID="24.04"' /etc/os-release; then
    warn "This script is written for Ubuntu 24.04; this server runs: $(. /etc/os-release && echo "$PRETTY_NAME")"
    read -r -p "Continue anyway? [y/N] " answer
    [[ $answer == [yY] ]] || exit 1
fi

export DEBIAN_FRONTEND=noninteractive
RAM_MB=$(awk '/MemTotal/ {print int($2 / 1024)}' /proc/meminfo)

# Keep generated secrets across runs.
touch "$CREDENTIALS" && chmod 600 "$CREDENTIALS"
secret() { # name → existing value from the credentials file, or a new random one
    local value
    value=$(grep -E "^$1=" "$CREDENTIALS" | cut -d= -f2- || true)
    if [[ -z $value ]]; then
        value=$(openssl rand -hex 24)
        echo "$1=$value" >> "$CREDENTIALS"
    fi
    echo "$value"
}

step "System update, timezone ($TIMEZONE), base tools"
apt-get update -q
apt-get upgrade -yq
apt-get install -yq ca-certificates curl gnupg git unzip software-properties-common \
    ufw fail2ban unattended-upgrades acl
timedatectl set-timezone "$TIMEZONE"
dpkg-reconfigure -f noninteractive unattended-upgrades

step "Swap (needed for the asset build on small servers)"
if [[ $RAM_MB -le 4096 && $(swapon --show=NAME --noheadings) != *"/swapfile"* ]]; then
    fallocate -l 2G /swapfile
    chmod 600 /swapfile
    mkswap /swapfile
    swapon /swapfile
    grep -q '^/swapfile' /etc/fstab || echo '/swapfile none swap sw 0 0' >> /etc/fstab
    echo 'vm.swappiness=10' > /etc/sysctl.d/99-cms-swap.conf
    sysctl -p /etc/sysctl.d/99-cms-swap.conf
else
    echo "Skipped (${RAM_MB} MB RAM, or swap already present)."
fi

step "PHP $PHP (ondrej/php) with the required extensions"
add-apt-repository -y ppa:ondrej/php
apt-get update -q
apt-get install -yq "php$PHP-fpm" "php$PHP-cli" "php$PHP-common" "php$PHP-pgsql" "php$PHP-redis" \
    "php$PHP-gd" "php$PHP-intl" "php$PHP-mbstring" "php$PHP-xml" "php$PHP-curl" "php$PHP-zip" \
    "php$PHP-bcmath" "php$PHP-opcache"

cat > "/etc/php/$PHP/fpm/conf.d/99-cms.ini" <<'INI'
; CMS settings (docs/deployment.md §1)
upload_max_filesize = 20M
post_max_size = 25M
memory_limit = 256M
expose_php = Off
opcache.enable = 1
opcache.validate_timestamps = 0   ; deploy.sh reloads PHP-FPM
INI

# Roughly 1 PHP worker per 400 MB of RAM (docs/server-requirements.md).
MAX_CHILDREN=$(( RAM_MB / 400 )); (( MAX_CHILDREN < 5 )) && MAX_CHILDREN=5; (( MAX_CHILDREN > 40 )) && MAX_CHILDREN=40
sed -i -E "s/^pm.max_children = .*/pm.max_children = $MAX_CHILDREN/" "/etc/php/$PHP/fpm/pool.d/www.conf"
systemctl enable --now "php$PHP-fpm"
systemctl restart "php$PHP-fpm"

# Read the module list once: piping "php -m" into "grep -q" under pipefail
# reports a false failure when grep stops reading early.
modules=$(php -m)
missing=()
for extension in pgsql pdo_pgsql redis gd intl mbstring xml curl zip bcmath exif pcntl posix; do
    grep -qix "$extension" <<< "$modules" || missing+=("$extension")
done
if (( ${#missing[@]} )); then
    warn "PHP extensions missing: ${missing[*]}"
else
    echo "All required PHP extensions are loaded (Imagick is deliberately not installed)."
fi

step "Composer"
if ! command -v composer >/dev/null; then
    expected=$(curl -fsSL https://composer.github.io/installer.sig)
    php -r "copy('https://getcomposer.org/installer', '/tmp/composer-setup.php');"
    actual=$(php -r "echo hash_file('sha384', '/tmp/composer-setup.php');")
    if [[ $expected != "$actual" ]]; then
        rm -f /tmp/composer-setup.php
        echo "Composer installer checksum does not match; stopping." >&2
        exit 1
    fi
    php /tmp/composer-setup.php --install-dir=/usr/local/bin --filename=composer --quiet
    rm -f /tmp/composer-setup.php
fi
# Composer asks before running as root; deploys run it as www-data.
COMPOSER_ALLOW_SUPERUSER=1 composer --version --no-interaction

step "Node.js $NODE_MAJOR (NodeSource, build time only)"
if ! command -v node >/dev/null || [[ $(node -p 'process.versions.node.split(".")[0]') -lt $NODE_MAJOR ]]; then
    install -d -m 0755 /etc/apt/keyrings
    curl -fsSL https://deb.nodesource.com/gpgkey/nodesource-repo.gpg.key | gpg --dearmor --yes -o /etc/apt/keyrings/nodesource.gpg
    echo "deb [signed-by=/etc/apt/keyrings/nodesource.gpg] https://deb.nodesource.com/node_$NODE_MAJOR.x nodistro main" > /etc/apt/sources.list.d/nodesource.list
    apt-get update -q
    apt-get install -yq nodejs
fi
node --version

step "PostgreSQL (database \"cms\" owned by user \"cms\")"
apt-get install -yq postgresql postgresql-client
systemctl enable --now postgresql
DB_PASSWORD=$(secret DB_PASSWORD)
if [[ $(sudo -u postgres psql -tAc "SELECT 1 FROM pg_roles WHERE rolname = 'cms'") != 1 ]]; then
    sudo -u postgres psql -c "CREATE USER cms WITH PASSWORD '$DB_PASSWORD';"
fi
if [[ $(sudo -u postgres psql -tAc "SELECT 1 FROM pg_database WHERE datname = 'cms'") != 1 ]]; then
    sudo -u postgres psql -c "CREATE DATABASE cms OWNER cms;"
fi
PG_VERSION=$(ls /etc/postgresql | sort -n | tail -1)
# A quarter of RAM for shared_buffers, half for the planner's cache estimate.
cat > "/etc/postgresql/$PG_VERSION/main/conf.d/99-cms.conf" <<CONF
# CMS settings (docs/server-requirements.md); listens on localhost only by default.
shared_buffers = $(( RAM_MB / 4 ))MB
effective_cache_size = $(( RAM_MB / 2 ))MB
CONF
systemctl restart postgresql

step "Redis (localhost only, password, never evicts queued jobs)"
apt-get install -yq redis-server
REDIS_PASSWORD=$(secret REDIS_PASSWORD)
if ! grep -q '^# cms-setup' /etc/redis/redis.conf; then
    cat >> /etc/redis/redis.conf <<CONF

# cms-setup (docs/deployment.md §3.1)
bind 127.0.0.1 -::1
requirepass $REDIS_PASSWORD
maxmemory $(( RAM_MB / 16 ))mb
maxmemory-policy noeviction
CONF
fi
systemctl enable redis-server
systemctl restart redis-server

step "nginx, Supervisor, certbot"
apt-get install -yq nginx supervisor certbot python3-certbot-nginx
systemctl enable --now nginx supervisor

step "App directories and the www-data deploy user"
mkdir -p "$APP_DIR"/{releases,shared/storage}
# deploy.sh runs as www-data: it needs its own SSH key (GitHub deploy key) and caches.
mkdir -p "$DEPLOY_HOME"/{.ssh,.cache,.config,.npm,.composer}
chown -R www-data:www-data "$APP_DIR" "$DEPLOY_HOME"/{.ssh,.cache,.config,.npm,.composer}
chmod 700 "$DEPLOY_HOME/.ssh"
if [[ ! -f $DEPLOY_HOME/.ssh/id_ed25519 ]]; then
    sudo -u www-data ssh-keygen -t ed25519 -N '' -C "cms-deploy@$(hostname)" -f "$DEPLOY_HOME/.ssh/id_ed25519" >/dev/null
fi
sudo -u www-data bash -c "ssh-keyscan -t ed25519 github.com >> '$DEPLOY_HOME/.ssh/known_hosts' 2>/dev/null; sort -u -o '$DEPLOY_HOME/.ssh/known_hosts' '$DEPLOY_HOME/.ssh/known_hosts'"
echo "www-data ALL=(root) NOPASSWD: /usr/bin/systemctl reload php$PHP-fpm" > /etc/sudoers.d/cms-deploy
chmod 440 /etc/sudoers.d/cms-deploy
visudo -cf /etc/sudoers.d/cms-deploy >/dev/null

step "Firewall (SSH, HTTP, HTTPS) and fail2ban"
ufw allow OpenSSH
ufw allow 'Nginx Full'
ufw --force enable
systemctl enable --now fail2ban

cat <<DONE

$(printf '\033[1;32m')Server ready.$(printf '\033[0m') Passwords are in $CREDENTIALS (DB_PASSWORD, REDIS_PASSWORD).

Next (docs/deployment.md):

 1. Add this deploy key to GitHub → repository → Settings → Deploy keys (read-only):
    $(cat "$DEPLOY_HOME/.ssh/id_ed25519.pub")

 2. Point the DNS records (admin., the two sites, www.) at this server: $(curl -fsS4 --max-time 5 https://ifconfig.me 2>/dev/null || echo "<server IP>")

 3. Clone once and create the .env (§3.2–3.3):
      sudo -u www-data git clone --depth 1 $REPO /tmp/cms
      sudo -u www-data cp -r /tmp/cms/storage/. $APP_DIR/shared/storage/
      sudo -u www-data cp /tmp/cms/.env.example $APP_DIR/shared/.env
      sudo -u www-data nano $APP_DIR/shared/.env
    Use DB_USERNAME=cms, DB_DATABASE=cms, DB_PASSWORD and REDIS_PASSWORD from $CREDENTIALS.

 4. First deploy, then seed and create the superadmin (§3.4):
      sudo -u www-data REPO=$REPO bash /tmp/cms/deploy/deploy.sh main
    The first run stops at cms:check: seed and create the superadmin as described in §3.4, then run it again.

 5. nginx + HTTPS, Horizon and cron (§3.5), then: sudo -u www-data php $APP_DIR/current/artisan cms:check

Recommended: log in with an SSH key, then set "PasswordAuthentication no" in
/etc/ssh/sshd_config.d/ and run "systemctl reload ssh". Keep a second session
open while you test it.
DONE
