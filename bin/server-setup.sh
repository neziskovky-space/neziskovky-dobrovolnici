#!/usr/bin/env bash
# One-time VPS setup for CI deploys. Run as a sudoer on the server:
#   sudo bash server-setup.sh "ssh-ed25519 AAAA... neziskovky-dobrovolnici-deploy"
# Creates user `deploy` whose key can only rsync into this plugin's directory (rrsync, no shell).
set -euo pipefail

PUBKEY=${1:?usage: sudo bash server-setup.sh "<public key>"}
DIR=/srv/www/wordpress/wp-content/plugins/neziskovky-dobrovolnici
AUTH=/home/deploy/.ssh/authorized_keys

id deploy >/dev/null 2>&1 || adduser --system --group --shell /bin/bash --home /home/deploy deploy
install -d -o deploy -g deploy -m 755 "$DIR"
install -d -o deploy -g deploy -m 700 /home/deploy/.ssh
touch "$AUTH"
grep -qF "$PUBKEY" "$AUTH" || echo "command=\"/usr/bin/rrsync $DIR\",restrict $PUBKEY" >> "$AUTH"
chown deploy:deploy "$AUTH" && chmod 600 "$AUTH"

echo "OK: deploy user can rsync into $DIR"
