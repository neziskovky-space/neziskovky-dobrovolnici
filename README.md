# Neziskovky - Dobrovoľníci

WordPress plugin: volunteer management system.

## Ponuky, organizations, signup
Moved from the Code Snippets snippets "Volunteers Management" and "AJAX Snippets" (`includes/access.php`, `includes/volunteers.php`). Loads only when those snippets are inactive.
- Access: org managers (`um_custom_role_2`, user meta `organization`) see and edit their organizations and those organizations' ponuky; they can't delete what they didn't author. Site admins can manage users of their own site.
- Post titles follow ACF name fields; ponuky past their `do` date are unpublished daily; 750-word limit on ponuka texts.
- Registration (Ultimate Member) creates a draft organization and sends Brevo template 2.
- Signup: AJAX action `send_email` (Oxygen template) → Brevo templates 1 (coordinator) and 6 (volunteer); saves the signup when the coordinator email is accepted.
- Brevo API key: `define( 'NVMS_BREVO_API_KEY', '…' )` in wp-config.php, or Spätná väzba → Nastavenia. Never in code.

## Môj účet (volunteer account)
Page `/dobrovolnik/` with `[nvms_ucet]` (created automatically, never reusing an unrelated page; set in Spätná väzba → Nastavenia). Volunteers (`um_custom_role_1`) get a sidebar with:
- **Moje dobrovoľníctvo**: *Aktuálne* / *Minulé*. A ponuka is current until its event date (`konanie_od`/`konanie_do`) passes, or while published if it has none. "Zrušiť prihlásenie" removes the volunteer, cancels the pending feedback email and emails the coordinator (`coordinator_email`). Past rows link to the feedback form ("Ohodnotiť") once the email was sent. On the ponuka page itself, a signed-up volunteer sees an outlined "Odhlásiť sa" instead of "Chcem pomôcť" (the template button stays hidden in the DOM).
- **Môj profil**: name, email, phone, gender, oblasti (choices of the ponuka ACF field *Oblasti dobrovoľníctva*), okres, newsletter; account deletion (type own email; answered feedback stays for statistics).

**Zapnúť Môj účet** (settings): volunteers land on the page after login and the "Prihlásenie" menu item becomes "Môj účet". Off = page reachable only by direct link.

## Feedback email
- Records signup date when a volunteer is added to a `ponuka` (ACF field `dobrovolnici`).
- Hourly cron sends a feedback email 30 days after signup, from the date set in settings.
- One-time admin backfill for a whole year.
- Public feedback page (`[nvms_feedback]`), responses in admin, CSV export.
- Sends via `wp_mail` with the built-in HTML template `templates/email-feedback.php` (site icon + site name; brand colours at the top of the file; logo overridable via the `nvms_email_logo_url` filter).
  Deliverability depends on the site's mail setup (e.g. an SMTP plugin with SPF/DKIM for the sending domain).

## Tests

Integration tests run against a real WordPress and clean up after themselves (no real mail is sent):

```
WP_LOAD=/path/to/wp-load.php php -d zend.assertions=1 -d assert.exception=1 tests/integration/run.php
```

## Deploy

Trunk-based: `main` = production, and `main` is protected (changes only via pull request with green lint; no force-push, no deletion — for anyone, including CI).

Every merge to `main` → GitHub Actions lints (PHP 7.4 + 8.4), runs the integration tests (fresh WordPress + MySQL), computes the version (latest `v*` tag + bump), tags the merged commit, creates a GitHub release, rsyncs to the VPS (`/srv/www/wordpress/wp-content/plugins/neziskovky-dobrovolnici`) with the version stamped into the files, and smoke-tests the site. Files in `.distignore` are not deployed.

- Version bump: **patch** by default; `[minor]` or `[major]` in the merge commit message bumps more. The version in `main` is only the base for the first release; the real version is the tag (and what WordPress shows on the server).
- Redeploy without a new version: Actions → Release & deploy → Run workflow (bump `none`).
- Pull requests run lint + tests (both required to merge); deploy secrets live in the `production` environment, available to `main` only.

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
