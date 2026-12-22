#!/usr/bin/env bash
#
# On the LIVE server: let a standby copy (Raspberry Pi) read the backups, and
# nothing else (docs/standby.md). Creates the user "cms-standby", whose SSH key
# can only run a read-only rsync of the backup folder: no shell, no other files.
#
# Usage, as root:  bash standby-allow.sh "ssh-ed25519 AAAA... cms-standby@pi"
#
# Safe to run again; the key given last is the only one allowed.

set -euo pipefail

STANDBY_USER=cms-standby
STORAGE=/var/www/cms/shared/storage/app/private
BACKUPS="$STORAGE/${BACKUP_NAME:-cms-pondok}"
KEY=${1:-}

if [[ $EUID -ne 0 ]]; then
    echo "Run as root: sudo bash $0 \"<public key>\"" >&2
    exit 1
fi

if [[ ! $KEY =~ ^ssh-ed25519\ [A-Za-z0-9+/=]+(\ [A-Za-z0-9@._-]+)?$ ]]; then
    echo "Give the public key printed by standby-setup.sh, in quotes (it starts with ssh-ed25519)." >&2
    exit 1
fi

if [[ ! -d /var/www/cms/shared ]]; then
    echo "/var/www/cms/shared not found: run this on the live CMS server." >&2
    exit 1
fi

apt-get install -yq rsync acl
RRSYNC=$(command -v rrsync || true)
if [[ -z $RRSYNC ]]; then
    echo "rrsync not found (it comes with the rsync package on Ubuntu 24.04 and Debian 12+)." >&2
    exit 1
fi

id "$STANDBY_USER" >/dev/null 2>&1 || useradd --system --create-home --shell /bin/sh "$STANDBY_USER"
usermod -p '*' "$STANDBY_USER"   # no password login, keys only
HOME_DIR=$(getent passwd "$STANDBY_USER" | cut -d: -f6)

# Owned by root, so the user cannot change what its key may do.
install -d -m 755 -o root -g root "$HOME_DIR/.ssh"
printf 'restrict,command="%s -ro %s" %s\n' "$RRSYNC" "$BACKUPS" "$KEY" > "$HOME_DIR/.ssh/authorized_keys"
chmod 644 "$HOME_DIR/.ssh/authorized_keys"

# Read access to the backup folder, for present and future files; the folders
# above it can only be passed through.
[[ -d $BACKUPS ]] || sudo -u www-data mkdir -p "$BACKUPS"
folder=$STORAGE
while [[ $folder != /var/www ]]; do
    setfacl -m "u:$STANDBY_USER:x" "$folder"
    folder=$(dirname "$folder")
done
setfacl -R -m "u:$STANDBY_USER:rX" "$BACKUPS"
setfacl -d -m "u:$STANDBY_USER:rX" "$BACKUPS"

if ! sudo -u "$STANDBY_USER" ls "$BACKUPS" >/dev/null; then
    echo "The user $STANDBY_USER cannot read $BACKUPS." >&2
    exit 1
fi

echo "Done: $STANDBY_USER can read $BACKUPS ($(find "$BACKUPS" -maxdepth 1 -name '*.zip' | wc -l) backups)."
