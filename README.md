# Neziskovky - Dobrovoľníci

WordPress plugin: volunteer management system.

## Feedback email
- Records signup date when a volunteer is added to a `ponuka` (ACF field `dobrovolnici`).
- Hourly cron sends a feedback email 30 days after signup, from the date set in settings.
- One-time admin backfill for a whole year.
- Public feedback page (`[nvms_feedback]`), responses in admin, CSV export.
- Sends via `wp_mail` with the built-in HTML template `templates/email-feedback.php` (site icon + site name; brand colours at the top of the file; logo overridable via the `nvms_email_logo_url` filter).
  Deliverability depends on the site's mail setup (e.g. an SMTP plugin with SPF/DKIM for the sending domain).

## Deploy

Push to `main` → GitHub Actions lints (PHP 7.4 + 8.4), rsyncs to the VPS (`/srv/www/wordpress/wp-content/plugins/neziskovky-dobrovolnici`), then smoke-tests the site. Files in `.distignore` are not deployed.

The `deploy` user's SSH key can only rsync into the plugin directory (rrsync). Settings live in the `production` environment:

| Name | Kind | Value |
|---|---|---|
| `DEPLOY_SSH_KEY` | secret | private key of the deploy key pair |
| `DEPLOY_HOST` | variable | VPS address |
| `DEPLOY_USER` | variable | `deploy` |
| `DEPLOY_KNOWN_HOSTS` | variable | `ssh-keyscan -t ed25519 <host>` output (pinned) |
| `SMOKE_URLS` | variable | space-separated URLs that must return 200 |

One-time server setup: `sudo bash bin/server-setup.sh "<public key>"`.
Deploying does not activate the plugin; activate it per site: `wp --url=https://<site> plugin activate neziskovky-dobrovolnici`.

License: GPL-2.0-or-later
