# Standby copy on a Raspberry Pi

A Raspberry Pi keeps a second copy of the whole CMS (admin panel, both sites, database, uploads). Every night it fetches the live server's newest backup and restores it. If the VPS fails, the data is at your place, already proven to restore.

```
VPS   02:00  backup:run         database + uploads → encrypted .zip
Pi    03:00  cms:standby-sync   copy the newest .zip (read-only SSH key) → restore it here
             (tried again every hour until 12:00 if it failed or the Pi was off)
```

- **At most one day of work is lost**: what changed after the last 02:00 backup is not on the Pi.
- **The Pi connects to the VPS**, never the other way round. No port has to be opened on your router.
- **Nothing is sent from the Pi**: `CMS_STANDBY=true` blocks social posts, WhatsApp, SIAKAD and email, and the public forms refuse entries. The restored data contains the live tokens, so keep this on.
- **Changes made on the Pi are lost** at the next sync. The admin shows a warning on every page.
- The Pi keeps the last 7 archives (`CMS_STANDBY_KEEP`), so it is also the off-site backup.

## 1. What you need

| | |
|---|---|
| Raspberry Pi 4 | 2 GB memory or more, wired network if possible |
| Storage | SD card of 32 GB or more ("High Endurance" or A2). About 10 × the size of one backup must be free. |
| System | Raspberry Pi OS **Lite 64-bit (Trixie)**, written with Raspberry Pi Imager; turn on SSH there |
| Live server | `MEDIA_DISK=public`, `BACKUP_DISKS=local` and a `BACKUP_ARCHIVE_PASSWORD` |

SD cards wear out, and this one is written to every night. The setup keeps writes low (unchanged photos are not written again). A small USB SSD is the best later upgrade: write the same system to it and start the Pi from it. If the card dies, nothing is lost: set up a new one with these steps.

The Pi holds personal data (registrations, family documents) in readable form. Keep it in a locked room, use a strong password, and do not forward ports to it.

`MEDIA_DISK=public` costs nothing: uploads are on the VPS's own disk and are part of the backup. Watch the disk there: the backups may use up to `BACKUP_MAX_MEGABYTES` (10 GB) besides the uploads. Lower it on a small VPS.

## 2. Prepare the Pi

From your computer, in the project folder:

```bash
scp deploy/standby-setup.sh <user>@<pi-address>:
ssh <user>@<pi-address>
sudo VPS_HOST=<vps-address> bash standby-setup.sh
```

It takes a while, and ends with two public keys and the next commands.

## 3. Connect it

1. **GitHub** → repository → Settings → Deploy keys → add the first key (read-only).
2. **On the VPS**, allow the second key to read the backup folder, and nothing else:
   ```bash
   scp deploy/standby-allow.sh root@<vps-address>:
   ssh root@<vps-address>
   bash standby-allow.sh "ssh-ed25519 AAAA… cms-standby@raspberrypi"
   ```
3. **On the Pi**, copy `APP_KEY` and `BACKUP_ARCHIVE_PASSWORD` from the VPS's `/var/www/cms/shared/.env`. Type them yourself and do not send them by chat or email. With another `APP_KEY` the saved tokens cannot be read.
   ```bash
   sudo -u www-data nano /var/www/cms/shared/.env
   ```
4. **On the Pi**, install the app and make the first copy:
   ```bash
   sudo -u www-data git clone --depth 1 git@github.com:aknbrp-collab/cms-2.git /tmp/cms
   sudo -u www-data cp -r /tmp/cms/storage/. /var/www/cms/shared/storage/
   sudo -u www-data bash /tmp/cms/deploy/deploy.sh main
   sudo -u www-data php /var/www/cms/current/artisan cms:standby-sync
   ```

The first connection stores the VPS's SSH host key; if that key changes later, the sync stops with an error instead of trusting another server.

## 4. Open the copy

On a computer in the same network, add one line to the hosts file (`C:\Windows\System32\drivers\etc\hosts`, opened as administrator, or `/etc/hosts`):

```
192.168.1.50  admin.pi.test pondok.pi.test mahad.pi.test
```

with the Pi's address. Then open `http://admin.pi.test` and log in with your normal account. **System → Data & backups** shows when the data is from and whether the last sync worked. A passkey only works on the live address: use your password there.

## 5. Keep an eye on it

A copy that stopped months ago is worse than none, because you count on it.

- **Automatic (free):** make a check at healthchecks.io (or similar) with a period of 1 day and a grace time of 12 hours, and put its address in `CMS_STANDBY_PING_URL`. The Pi calls it after every good sync; when the calls stop, the service emails you. The address contains no data. Then run `sudo -u www-data php /var/www/cms/current/artisan optimize`.
- **By hand:** look at Data & backups on the Pi once a month and open a recent news item.

**After every deploy on the VPS, deploy on the Pi too:**

```bash
sudo -u www-data bash /var/www/cms/current/deploy/deploy.sh main
```

If you forget, the sync still runs but reports "The live server runs a newer version of the CMS".

## 6. When the VPS has a problem

### The VPS is lost or its data is damaged: restore from the Pi

1. If the data is damaged but the VPS still runs, first stop the Pi from fetching a damaged backup. On the Pi: `sudo mv /etc/cron.d/cms /root/cms-cron`.
2. Set up the (new) VPS as in [deployment.md](deployment.md) §3, with the **same `APP_KEY` and `BACKUP_ARCHIVE_PASSWORD`**. Keep a copy of both in a password manager; they are also in the Pi's `.env`.
3. Copy an archive from the Pi. On the Pi:
   ```bash
   sudo ls /var/www/cms/shared/storage/app/private/cms-pondok/
   sudo scp /var/www/cms/shared/storage/app/private/cms-pondok/<date>.zip root@<vps-address>:/tmp/
   ```
4. On the VPS:
   ```bash
   chown www-data /tmp/<date>.zip
   sudo -u www-data php /var/www/cms/current/artisan cms:restore /tmp/<date>.zip --no-backup
   sudo -u www-data php /var/www/cms/current/artisan migrate --force
   rm /tmp/<date>.zip
   ```
   Leave out `--no-backup` if the VPS still has data worth keeping.
5. Run `standby-allow.sh` on a new VPS again. On the Pi, set the new `CMS_STANDBY_HOST`, run `php artisan optimize`, and put the cron file back: `sudo mv /root/cms-cron /etc/cron.d/cms`.

### The VPS is down for days: let the Pi serve the websites

Only when the VPS is really off. Two live servers would both send posts and messages, and one of them would lose its data.

1. In the Pi's `.env`: `CMS_STANDBY=false`, the live `APP_URL` and `ADMIN_DOMAIN`, `SESSION_SECURE_COOKIE=true`, and the mail, Fonnte, SIAKAD and social settings of the VPS. Keep `QUEUE_CONNECTION=sync`.
2. Change `server_name` in `/etc/nginx/sites-available/cms` to the live domains, then `sudo systemctl reload nginx`.
3. Publish it without opening ports with a Cloudflare Tunnel (free; the domain's DNS must be at Cloudflare). Set `TRUSTED_PROXIES=127.0.0.1`.
4. `sudo -u www-data php /var/www/cms/current/artisan optimize`

To go back, the Pi now has the newest data: run `backup:run` on the Pi, restore that archive on the VPS as above, point the DNS back, and only then set `CMS_STANDBY=true` and the old addresses on the Pi again.

## 7. Troubleshooting

| Message | What to do |
|---|---|
| Permission denied (publickey) | Run `standby-allow.sh` on the VPS with the Pi's second key. If the VPS limits SSH users (`AllowUsers`), add `cms-standby`. |
| Host key verification failed | The VPS was reinstalled: `sudo -u www-data ssh-keygen -R <vps-address>`. If it was not, find out why before going on. |
| The live server has no backups yet | On the VPS: `php artisan backup:run`, and check the cron line. |
| The newest backup … is more than a day old | The nightly backup on the VPS stopped: `php artisan backup:list` there. |
| The archive could not be read | `BACKUP_ARCHIVE_PASSWORD` differs from the VPS. |
| Not enough free space | Lower `CMS_STANDBY_KEEP`, or use larger storage. |
| Permission denied (13) while copying | Backups made by another user: run `standby-allow.sh` again. |
