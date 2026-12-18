# Volunteer account ("Môj účet") — design

Date: 2026-12-18 · Status: approved in brainstorming (taxonomy replaced by existing ACF field after data check), pending spec review

## Problem

Volunteers (role `um_custom_role_1`, ~2 500 accounts) log in and land on the homepage. There is no place to see the ponuky they signed up for, withdraw, give feedback, or edit their profile. UM's `/account/` exists but is unlinked and unwanted.

## Research summary

Golden, Better Impact, Galaxy Digital, Benevity, InitLive, Idealist, Doit, Offero: common pattern is a "My opportunities" list (upcoming / past), self-service cancel that notifies the org, editable profile (contact, interests, location, communication prefs) and account deletion. Hours, badges, certificates, saved offers, messaging are nice-to-have — out of scope.

## Scope

In: one account page with left sidebar (BuddyBoss-style profile card), tabs *Moje ponuky* (Aktuálne / Minulé, withdraw, feedback link) and *Môj profil* (registration fields + oblasti + okres, delete account), oblasti from the existing ponuka ACF field, login redirect, menu label, feature switch.

Out: photo upload, password change form (link to UM reset), hours, certificates, recommendations, accepted/declined workflow, email change confirmation flow.

## Journeys

| # | Journey | Behaviour |
|---|---------|-----------|
| J1 | First login | Redirect to `/moj-ucet/`. Empty state "Zatiaľ ste sa neprihlásili na žiadnu ponuku" + button to ponuky. Profile card shows completeness bar + "Doplniť profil →" when < 100 %. |
| J2 | Check signup | *Aktuálne* tab: title (link), organizácia, "Prihlasovanie do" date (or event date `konanie_od`–`konanie_do` when set), coordinator name + email, button "Zrušiť prihlásenie". Sorted by `do` ascending. |
| J3 | Withdraw | JS `confirm()` → POST. Remove user from ponuka `dobrovolnici`, delete unsent `nvms_feedback` row (user + ponuka, `sent_at IS NULL`), email coordinator, redirect with notice. Only for current ponuky. |
| J4 | After ponuka | *Minulé* tab, newest first. Feedback cell: none (no row or not sent), "Ohodnotiť" (sent, unanswered → existing token URL), "✓ Ohodnotené" (answered). |
| J5 | Edit profile | Form, save, notice "Profil uložený". Link "Zmeniť heslo" → UM password-reset page. |
| J6 | Next opportunity | Sidebar "Hľadať ponuky" → `nvms_offers_url()`. |
| J7 | Delete account | Section "Zrušiť účet"; must type own email. Removes user from all ponuky, anonymises feedback (`user_id = 0`), deletes user, logs out, home with notice. |
| J8 | Log out | Sidebar "Odhlásiť sa" → `wp_logout_url( home_url() )`. |

## Architecture

### Files

- `includes/account.php` (new): shortcode `[nvms_ucet]`, rendering (sidebar, tabs), POST handlers on `init` (`nvms_withdraw`, `nvms_profile`, `nvms_delete`), login redirect, menu label filter.
- `neziskovky-dobrovolnici.php`: require `account.php`; page creation alongside the feedback page.
- `includes/admin.php`: settings `nvms_account_page_id` ("Stránka účtu") and `nvms_account_enabled` ("Zapnúť Môj účet", default off).
- `uninstall.php`: delete the two new options.

### Page and routing

- Page "Môj účet", slug `moj-ucet`, content `[nvms_ucet]`, created if missing (same pattern as `nvms_maybe_create_page()`), ID in `nvms_account_page_id`.
- `?tab=ponuky` (default), `?tab=profil`; full page loads, no JS except the withdraw confirm.
- Logged out → redirect to UM login page with `redirect_to` back.
- Logged in, not a volunteer (no `um_custom_role_1`) → short message + link to wp-admin.

### Feature switch `nvms_account_enabled`

Off: page works when opened directly (for BDC preview); no login redirect, menu unchanged.
On: volunteers' login redirect goes to the account page (UM filter on the after-login redirect, role `um_custom_role_1` only); `wp_nav_menu_objects` renames the item linking to `/prihlasenie/` to "Môj účet" with the account URL for logged-in users.

### Data (no new tables)

- **Signups**: `ponuka` posts (any status) where meta `dobrovolnici` LIKE `"<user_id>"` (ACF serialized string IDs), then exact check with `nvms_ids()`.
- **Current vs past**: ACF `do` is *Prihlasovanie do* (signup deadline); the daily archive job drafts ponuky once it passes. Rule: event date (`konanie_do`, else `konanie_od`) set → current while ≥ today, any status. No event date → current while `post_status = publish`. Otherwise past. Known limit: long-term ponuky without event dates move to *Minulé* when signups close.
- **Coordinator contact**: ponuka meta `coordinator_name`, `coordinator_email` (same as the signup email in `nvms_ajax_signup()`). No phone stored on ponuka — not shown.
- **Feedback status**: latest `nvms_feedback` row for (user_id, ponuka_id).
- **Profile**: `first_name`, `last_name`, `user_email`, `telephone`, `volunteer_gender` (muž / žena / iné / nechcem uviesť), `newsletter` (UM checkbox format: array with the option label, or empty), new `nvms_oblasti` (array of choice labels from ACF field `oblasti_dobrovolnictva`, read via `acf_get_field()` so BDC edits choices in ACF), new `nvms_okres` (string).
- **Okres options**: Bratislava I, Bratislava II, Bratislava III, Bratislava IV, Bratislava V, Malacky, Pezinok, Senec, iné.
- **Completeness**: 7 equal items — first name, last name, email, phone, gender, ≥ 1 oblasť, okres.

### Oblasti

Reuse ACF select `oblasti_dobrovolnictva` (key `field_65b38234a880e`, 28 choices) already on every ponuka. Profile checkboxes list its choices; no new taxonomy. Enables later matching volunteer oblasti ↔ ponuka oblasti.

### Handlers

All: `is_user_logged_in()`, volunteer role, `wp_verify_nonce` per action, `wp_unslash` + sanitize, PRG redirect with `nvms_msg` query arg rendered as notice.

- **Withdraw** (`ponuka_id`): user must be in `dobrovolnici` and ponuka current, else neutral notice. Update meta via `update_post_meta` with string IDs (ACF format); delete unsent feedback row; `wp_mail` to coordinator email, subject "Dobrovoľník sa odhlásil z ponuky {title}", plain text (volunteer name, email, phone, ponuka, link), Reply-To volunteer. Mail failure → `error_log`, withdrawal still succeeds.
- **Profile**: first/last name, valid email, phone required; email unique (`email_exists` ≠ self). Errors → re-render with values and per-field messages (no redirect). Save via `wp_update_user` + `update_user_meta`; oblasti filtered to current ACF choices; okres to the allowed list.
- **Delete**: typed email must equal `user_email` (case-insensitive). Remove ID from every ponuka `dobrovolnici`; `UPDATE nvms_feedback SET user_id = 0 WHERE user_id = X`; if multisite and user belongs to other blogs → `remove_user_from_blog`, else `wpmu_delete_user` / `wp_delete_user`; `wp_logout()`; redirect home with notice. Non-volunteers refused.

## UI

Layout B (approved mockup): left sidebar 240 px — profile card (initials avatar in brand colour, name, "Dobrovoľník/čka od {registration year}", completeness bar), menu: Moje ponuky, Môj profil, Hľadať ponuky, Odhlásiť sa. Main area: tab content; *Moje ponuky* has pills Aktuálne (n) / Minulé (n).

Below 768 px: profile card hidden, menu becomes horizontal tab strip.

CSS inline on the page only, scoped `.nvms-acc`, brand colour from existing plugin colour setting. Gender-neutral copy uses "/á" forms as the feedback page does.

## Errors

| Case | Result |
|------|--------|
| Bad / expired nonce | Notice "Platnosť formulára vypršala, skúste znova", no change |
| Withdraw: not signed up / past ponuka | Neutral notice, no change |
| Coordinator mail fails | Withdraw done, `error_log` |
| Profile invalid | Form re-rendered with values + field errors |
| Delete: wrong confirmation email | Refused, nothing deleted |

## Testing

Integration (`tests/integration/run.php`):
1. Account page renders Aktuálne / Minulé split correctly (published future `do`, past `do`, draft, no `do`).
2. Feedback cell states (none / Ohodnotiť / Ohodnotené).
3. Withdraw removes meta, deletes unsent feedback row, sends coordinator mail; past ponuka refused.
4. Bad nonce changes nothing.
5. Profile save + validation; duplicate email rejected.
6. Delete anonymises feedback, removes user from ponuky, deletes user; wrong email refused.
7. Switch off: no redirect, menu unchanged; switch on: volunteer redirect + menu label, coordinator unaffected.

E2E (Playwright, local): volunteer logs in → account page, sees signups, withdraws one, edits profile; screenshots desktop + mobile.

## Rollout

PR → CI → merge → auto v0.1.5 deploy with switch **off**. Page auto-created on prod. BDC previews `/moj-ucet/` with a volunteer account, then the switch is turned on in Spätná väzba → Nastavenia. Not before the 2026 feedback send (21. 12.) finishes, unless BDC asks.
