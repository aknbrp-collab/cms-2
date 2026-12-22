#!/usr/bin/env bash
#
# One-time setup of a Raspberry Pi as standby copy of the CMS (docs/standby.md).
# For Raspberry Pi OS Lite 64-bit, "Trixie" (Debian 13): it has PHP 8.4 and
# PostgreSQL 17. No Redis and no Horizon: a copy has no background work.
#
# Usage, as root on the Pi:  VPS_HOST=203.0.113.10 bash standby-setup.sh
#
#   VPS_HOST   address of the live server (required)
#   VPS_PORT   its SSH port (default 22)
#   SUFFIX     the copy opens as admin.SUFFIX, pondok.SUFFIX and mahad.SUFFIX
#              on the local network (default pi.test)
#
# Safe to run again: an existing .env, keys and passwords are kept.

set -euo pipefail

PHP=8.4
NODE_MAJOR=22
APP_DIR=/var/www/cms
DEPLOY_HOME=/var/www
CREDENTIALS=/root/cms-credentials.txt
TIMEZONE=${TIMEZONE:-Asia/Jakarta}
REPO=${REPO:-git@github.com:aknbrp-collab/cms-2.git}
VPS_PORT=${VPS_PORT:-22}
SUFFIX=${SUFFIX:-pi.test}

step() { printf '\n\033[1;34m==> %s\033[0m\n' "$*"; }

if [[ $EUID -ne 0 ]]; then
    echo "Run as root: sudo VPS_HOST=... bash $0" >&2
    exit 1
fi
if [[ -z ${VPS_HOST:-} ]]; then
    echo "Set VPS_HOST to the address of the live server." >&2
    exit 1
fi
if ! grep -q 'VERSION_CODENAME=trixie' /etc/os-release || [[ $(dpkg --print-architecture) != arm64 && $(dpkg --print-architecture) != amd64 ]]; then
    echo "This needs Raspberry Pi OS Lite 64-bit (Trixie). Write it to the card with Raspberry Pi Imager." >&2
    exit 1
fi

export DEBIAN_FRONTEND=noninteractive
RAM_MB=$(awk '/MemTotal/ {print int($2 / 1024)}' /proc/meminfo)

step "System update and packages"
apt-get update -q
apt-get upgrade -yq
apt-get install -yq ca-certificates curl gnupg git unzip rsync openssh-client sudo acl cron unattended-upgrades \
    nginx postgresql postgresql-client composer \
    "php$PHP-fpm" "php$PHP-cli" "php$PHP-pgsql" "php$PHP-gd" "php$PHP-intl" "php$PHP-mbstring" \
    "php$PHP-xml" "php$PHP-curl" "php$PHP-zip" "php$PHP-bcmath"
timedatectl set-timezone "$TIMEZONE"

step "Node.js $NODE_MAJOR (build time only)"
if ! command -v node >/dev/null || [[ $(node -p 'process.versions.node.split(".")[0]') -lt $NODE_MAJOR ]]; then
    install -d -m 0755 /etc/apt/keyrings
    curl -fsSL https://deb.nodesource.com/gpgkey/nodesource-repo.gpg.key | gpg --dearmor --yes -o /etc/apt/keyrings/nodesource.gpg
    echo "deb [signed-by=/etc/apt/keyrings/nodesource.gpg] https://deb.nodesource.com/node_$NODE_MAJOR.x nodistro main" > /etc/apt/sources.list.d/nodesource.list
    apt-get update -q
    apt-get install -yq nodejs
fi

step "PHP and PostgreSQL settings"
cat > "/etc/php/$PHP/fpm/conf.d/99-cms.ini" <<'INI'
upload_max_filesize = 20M
post_max_size = 25M
memory_limit = 256M
expose_php = Off
opcache.enable = 1
opcache.validate_timestamps = 0   ; deploy.sh reloads PHP-FPM
INI
systemctl restart "php$PHP-fpm"

touch "$CREDENTIALS" && chmod 600 "$CREDENTIALS"
DB_PASSWORD=$(grep -E '^DB_PASSWORD=' "$CREDENTIALS" | cut -d= -f2- || true)
if [[ -z $DB_PASSWORD ]]; then
    DB_PASSWORD=$(openssl rand -hex 24)
    echo "DB_PASSWORD=$DB_PASSWORD" >> "$CREDENTIALS"
fi
if [[ $(sudo -u postgres psql -tAc "SELECT 1 FROM pg_roles WHERE rolname = 'cms'") != 1 ]]; then
    sudo -u postgres psql -c "CREATE USER cms WITH PASSWORD '$DB_PASSWORD';"
fi
if [[ $(sudo -u postgres psql -tAc "SELECT 1 FROM pg_database WHERE datname = 'cms'") != 1 ]]; then
    sudo -u postgres psql -c "CREATE DATABASE cms OWNER cms;"
fi
PG_VERSION=$(ls /etc/postgresql | sort -n | tail -1)
# Fewer writes to the SD card. After a power cut the last moments may be
# missing, which does not matter: the next sync replaces everything.
cat > "/etc/postgresql/$PG_VERSION/main/conf.d/99-cms.conf" <<CONF
shared_buffers = $(( RAM_MB / 8 ))MB
wal_level = minimal
max_wal_senders = 0
synchronous_commit = off
checkpoint_timeout = 30min
CONF
systemctl restart postgresql

step "App directories and SSH keys"
mkdir -p "$APP_DIR"/{releases,shared/storage} "$DEPLOY_HOME"/{.ssh,.cache,.config,.npm,.composer}
chown -R www-data:www-data "$APP_DIR" "$DEPLOY_HOME"/{.ssh,.cache,.config,.npm,.composer}
chmod 700 "$DEPLOY_HOME/.ssh"
for name in id_ed25519 standby_ed25519; do
    [[ -f $DEPLOY_HOME/.ssh/$name ]] || sudo -u www-data ssh-keygen -t ed25519 -N '' -C "cms-${name%_ed25519}@$(hostname)" -f "$DEPLOY_HOME/.ssh/$name" >/dev/null
done
sudo -u www-data bash -c "ssh-keyscan -t ed25519 github.com >> '$DEPLOY_HOME/.ssh/known_hosts' 2>/dev/null; sort -u -o '$DEPLOY_HOME/.ssh/known_hosts' '$DEPLOY_HOME/.ssh/known_hosts'"
echo "www-data ALL=(root) NOPASSWD: /usr/bin/systemctl reload php$PHP-fpm" > /etc/sudoers.d/cms-deploy
chmod 440 /etc/sudoers.d/cms-deploy
visudo -cf /etc/sudoers.d/cms-deploy >/dev/null

step "Settings ($APP_DIR/shared/.env)"
if [[ ! -f $APP_DIR/shared/.env ]]; then
    cat > "$APP_DIR/shared/.env" <<ENV
APP_NAME="CMS Pondok (standby)"
APP_ENV=production
APP_DEBUG=false
APP_URL=http://admin.$SUFFIX
APP_TIMEZONE=$TIMEZONE
CMS_LOCALE=id
APP_FALLBACK_LOCALE=en

# Copy these two from the live server's .env. Without them the backup cannot be opened.
APP_KEY=
BACKUP_ARCHIVE_PASSWORD=

CMS_STANDBY=true
CMS_STANDBY_HOST=$VPS_HOST
CMS_STANDBY_PORT=$VPS_PORT
CMS_STANDBY_USER=cms-standby
CMS_STANDBY_KEY=$DEPLOY_HOME/.ssh/standby_ed25519
CMS_STANDBY_KEEP=7
CMS_STANDBY_PING_URL=

ADMIN_DOMAIN=admin.$SUFFIX
SITE_PONDOK_DOMAIN=pondok.$SUFFIX
SITE_MAHAD_DOMAIN=mahad.$SUFFIX

DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=cms
DB_USERNAME=cms
DB_PASSWORD=$DB_PASSWORD

SESSION_DRIVER=file
SESSION_SECURE_COOKIE=false
CACHE_STORE=file
QUEUE_CONNECTION=sync
FILESYSTEM_DISK=local
MEDIA_DISK=public
MAIL_MAILER=array
BACKUP_NAME=${BACKUP_NAME:-cms-pondok}
BACKUP_DISKS=local
LOG_CHANNEL=daily
LOG_DAILY_DAYS=7
LOG_LEVEL=warning
SOCIAL_DRIVER=fake
SIAKAD_DRIVER=fake
ENV
    chown www-data:www-data "$APP_DIR/shared/.env"
    chmod 640 "$APP_DIR/shared/.env"
else
    echo "Kept the existing file."
fi

step "nginx (local network, HTTP) and cron"
cat > /etc/nginx/sites-available/cms <<NGINX
server {
    listen 80;
    server_name admin.$SUFFIX pondok.$SUFFIX mahad.$SUFFIX;
    root $APP_DIR/current/public;
    index index.php;
    charset utf-8;
    client_max_body_size 20M;
    access_log off;

    location / { try_files \$uri \$uri/ /index.php?\$query_string; }

    location /storage/ {
        add_header Content-Security-Policy "default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'; sandbox" always;
        add_header X-Content-Type-Options "nosniff" always;
        try_files \$uri =404;
    }

    location ~ ^/index\.php(/|\$) {
        fastcgi_pass unix:/run/php/php$PHP-fpm.sock;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME \$realpath_root\$fastcgi_script_name;
        fastcgi_param DOCUMENT_ROOT \$realpath_root;
        internal;
    }

    location ~ \.php\$ { return 404; }
    location ~ /\.(?!well-known).* { deny all; }
}
NGINX
ln -sfn /etc/nginx/sites-available/cms /etc/nginx/sites-enabled/cms
nginx -t
systemctl reload nginx
echo "* * * * * www-data cd $APP_DIR/current && php artisan schedule:run >> /dev/null 2>&1" > /etc/cron.d/cms

cat <<DONE

$(printf '\033[1;32m')Raspberry Pi ready.$(printf '\033[0m') Next (docs/standby.md, step 3):

 1. GitHub → repository → Settings → Deploy keys → add (read-only):
    $(cat "$DEPLOY_HOME/.ssh/id_ed25519.pub")

 2. On the live server, as root:
    bash standby-allow.sh "$(cat "$DEPLOY_HOME/.ssh/standby_ed25519.pub")"

 3. Fill in APP_KEY and BACKUP_ARCHIVE_PASSWORD, the same as on the live server:
    sudo -u www-data nano $APP_DIR/shared/.env

 4. Install the app and make the first copy:
    sudo -u www-data git clone --depth 1 $REPO /tmp/cms
    sudo -u www-data cp -r /tmp/cms/storage/. $APP_DIR/shared/storage/
    sudo -u www-data bash /tmp/cms/deploy/deploy.sh main
    sudo -u www-data php $APP_DIR/current/artisan cms:standby-sync
DONE
