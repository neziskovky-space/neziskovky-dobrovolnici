# Neziskovky - Dobrovoľníci

WordPress plugin: volunteer management system.

## Feedback email
- Records signup date when a volunteer is added to a `ponuka` (ACF field `dobrovolnici`).
- Hourly cron sends a feedback email 30 days after signup, from the date set in settings.
- One-time admin backfill for a whole year.
- Public feedback page (`[nvms_feedback]`), responses in admin, CSV export.
- Sends via `wp_mail` with the built-in HTML template `templates/email-feedback.php` (site icon + site name; brand colours at the top of the file; logo overridable via the `nvms_email_logo_url` filter).
  Deliverability depends on the site's mail setup (e.g. an SMTP plugin with SPF/DKIM for the sending domain).

License: GPL-2.0-or-later
