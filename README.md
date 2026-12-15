# Neziskovky - Dobrovoľníci

WordPress plugin: volunteer management system.

## Feedback email
- Records signup date when a volunteer is added to a `ponuka` (ACF field `dobrovolnici`).
- Hourly cron sends a feedback email 30 days after signup, from the date set in settings.
- One-time admin backfill for a whole year.
- Public feedback page (`[nvms_feedback]`), responses in admin, CSV export.
- Sends via Brevo template (params: `name`, `opportunity`, `organization`, `link_5`…`link_1`, `link_0`) or `wp_mail` fallback.

Brevo key: `define( 'NVMS_BREVO_API_KEY', '…' );` in `wp-config.php`.

License: GPL-2.0-or-later
