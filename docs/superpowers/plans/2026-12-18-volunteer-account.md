# Volunteer Account ("Môj účet") Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Logged-in volunteers get `/moj-ucet/` with a BuddyBoss-style sidebar, *Moje ponuky* (current/past, withdraw, feedback link) and *Môj profil* (edit, delete account).

**Architecture:** Three focused files in the existing plugin: `account-data.php` (pure data helpers), `account-actions.php` (POST handlers: withdraw / profile / delete), `account.php` (page, shortcode rendering, routing, login redirect, menu). No new tables; signups come from ponuka meta `dobrovolnici`, feedback state from `nvms_feedback`. Login redirect + menu label sit behind option `nvms_account_enabled` (default off).

**Tech Stack:** WordPress (multisite), PHP 7.4+, Ultimate Member 2.14 (login redirect filter `um_login_redirect_url`), ACF (ponuka fields), plain-PHP integration tests run against a real WP.

**Spec:** `docs/superpowers/specs/2026-12-18-volunteer-account-design.md`

## Global Constraints

- PHP 7.4 compatible (no `str_starts_with`, `match`, named args, union types). CI lints 7.4 and 8.4.
- Function prefix `nvms_`, constants `NVMS_`. Text in Slovak; gender-neutral forms with "/á" ("odhlásený/á").
- Volunteer role = `um_custom_role_1`; coordinator role = `um_custom_role_2`.
- ACF date meta is stored raw as `Ymd` strings: `do` = *Prihlasovanie do*, `konanie_od` / `konanie_do` = event dates.
- `dobrovolnici` is saved as an array of **string** user IDs (ACF user field format): `update_post_meta( $id, 'dobrovolnici', array_map( 'strval', $ids ) )`.
- Never use query var `p` (WP reserved) — use `nvms_p`.
- Every POST handler: logged in + volunteer + `wp_verify_nonce( …, 'nvms_<action>' )`; sanitize input, escape output.
- Commit messages end with:
  ```
  Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
  Claude-Session: https://claude.ai/code/session_01ARhWAH2cPsc85R7Yti2jJX
  ```
- Work on branch `feat/volunteer-account` (exists, spec committed). Do not push until Task 8.

### Local environment

```bash
PLUGIN="/Users/martinstarosta/Local Sites/dobrovolnictvoba/app/public/wp-content/plugins/neziskovky-dobrovolnici"
L="$HOME/Library/Application Support/Local"
PHP="$L/lightning-services/php-8.4.18+1/bin/darwin-arm64/bin/php"
SOCK="$L/run/p2zWlsNjU/mysql/mysqld.sock"
T(){ (cd "$PLUGIN" && "$PHP" -d memory_limit=1G -d mysqli.default_socket="$SOCK" -d zend.assertions=1 -d assert.exception=1 "tests/integration/$1"); }
# T run.php      → existing suite, must stay "ALL OK"
# T account.php  → new suite
```

Lint: `"$PHP" -l <file>`.

### Deviations from spec (decided while planning)

- **Delete account keeps sent/answered feedback rows with the (now orphaned) user ID** instead of `user_id = 0`: the table has `UNIQUE (user_id, ponuka_id)`, so zeroing collides when two deleted users share a ponuka. Unsent rows are deleted. After user deletion the ID identifies no one.
- **"Deleted" notice** is shown on the account page (logged-out view), not the homepage (homepage is not ours to render into).
- **Feedback page gets a rating chooser** when opened without `r` — needed because the "Ohodnotiť" link from the account has no pre-selected rating.
- Sort key for both lists: `konanie_od ?: konanie_do ?: do` (current ascending, empty last; past descending).

## File Structure

| File | Responsibility |
|------|----------------|
| `includes/account-data.php` (new) | Constants, role check, ponuka date/phase, user's ponuky, feedback status, oblasti choices, completeness, remove volunteer from ponuka |
| `includes/account-actions.php` (new) | `nvms_withdraw`, coordinator mail, profile clean/save, delete account, POST router on `init` |
| `includes/account.php` (new) | Page creation, URL helpers, shortcode `[nvms_ucet]` + rendering + CSS, logged-out redirect, robots, login redirect, menu label |
| `neziskovky-dobrovolnici.php` | require the three files; create account page on activation / lazy install |
| `includes/db.php` | bump `NVMS_DB_VERSION` to `'2'` (triggers lazy page creation on prod) |
| `includes/feedback-page.php` | rating chooser when no `r` |
| `includes/admin.php` | settings `nvms_account_enabled`, `nvms_account_page_id` |
| `uninstall.php` | delete the two options |
| `tests/integration/account.php` (new) | account suite |
| `tests/integration/run.php` | rating chooser check |
| `tests/integration/stub-post-types.php` | add volunteer role for CI |
| `.github/workflows/deploy.yml` | run `account.php` in CI |

---

### Task 1: Data helpers

**Files:**
- Create: `includes/account-data.php`
- Modify: `neziskovky-dobrovolnici.php` (require)
- Modify: `tests/integration/stub-post-types.php` (volunteer role)
- Modify: `.github/workflows/deploy.yml` (run new suite)
- Test: `tests/integration/account.php` (create)

**Interfaces:**
- Consumes: `nvms_ids( $value ): int[]` (signups.php), `nvms_table(): string` (db.php), `NVMS_DIR`.
- Produces:
  - `const NVMS_VOLUNTEER_ROLE = 'um_custom_role_1'`
  - `const NVMS_GENDERS = array( 'muž', 'žena', 'iné', 'nechcem uviesť' )`
  - `const NVMS_OKRESY = array( 'Bratislava I', …, 'iné' )`
  - `const NVMS_NEWSLETTER_LABEL = 'Súhlasím so zasielaním noviniek'`
  - `const NVMS_OBLASTI_FIELD = 'field_65b38234a880e'`
  - `nvms_is_volunteer( WP_User|null $user = null ): bool`
  - `nvms_ponuka_date( int $id ): string` (Ymd or '')
  - `nvms_ponuka_is_current( int $id ): bool`
  - `nvms_user_ponuky( int $user_id ): array{current: WP_Post[], past: WP_Post[]}`
  - `nvms_feedback_status( int $user_id, int $ponuka_id ): array{state: 'none'|'open'|'done', url?: string}`
  - `nvms_oblasti_choices(): string[]` (filter `nvms_oblasti_choices`)
  - `nvms_profile_completeness( int $user_id ): int` (0–100)
  - `nvms_remove_volunteer( int $ponuka_id, int $user_id ): bool`

- [ ] **Step 1: Write the failing test** — create `tests/integration/account.php`:

```php
<?php
/**
 * Integration test: volunteer account page (Môj účet). Real WordPress, creates and cleans its own data.
 *
 *   WP_LOAD=/path/to/wp-load.php php -d zend.assertions=1 -d assert.exception=1 tests/integration/account.php
 */

$_SERVER['HTTP_HOST']      = $_SERVER['HTTP_HOST'] ?? 'localhost';
$_SERVER['REQUEST_METHOD'] = 'GET';
require getenv( 'WP_LOAD' ) ?: dirname( __DIR__, 5 ) . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
require_once ABSPATH . 'wp-admin/includes/user.php';
if ( is_multisite() ) {
	require_once ABSPATH . 'wp-admin/includes/ms.php';
}

if ( '1' !== ini_get( 'zend.assertions' ) ) {
	fwrite( STDERR, "Run with -d zend.assertions=1 -d assert.exception=1\n" );
	exit( 1 );
}

function ok( $name ) {
	echo "  ✓ $name\n";
}

$pf = 'neziskovky-dobrovolnici/neziskovky-dobrovolnici.php';
if ( ! is_plugin_active( $pf ) ) {
	assert( ! is_wp_error( activate_plugin( $pf ) ), 'activate' );
}

global $wpdb;
$t = nvms_table();

$mails = array();
add_filter(
	'pre_wp_mail',
	function ( $null, $atts ) use ( &$mails ) {
		$mails[] = $atts;
		return true;
	},
	10,
	2
);
$redirect = '';
add_filter(
	'wp_redirect',
	function ( $location ) use ( &$redirect ) {
		$redirect = $location;
		throw new Exception( 'redirect' );
	}
);
add_filter( 'send_auth_cookies', '__return_false' );
add_filter(
	'nvms_oblasti_choices',
	function () {
		return array( 'Zvieratá', 'Seniori' );
	}
);
$opt_enabled = get_option( 'nvms_account_enabled' );

$users = array();
$mkuser = function ( $login, $role, $first = '', $last = '' ) use ( &$users ) {
	$id = wp_insert_user( array( 'user_login' => $login, 'user_email' => "$login@example.com", 'user_pass' => wp_generate_password(), 'role' => $role, 'first_name' => $first, 'last_name' => $last ) );
	assert( ! is_wp_error( $id ), "user $login" );
	$users[] = $id;
	return $id;
};
$vol   = $mkuser( 'nvms-acc-v', 'um_custom_role_1', 'Mária', 'Nová' );
$other = $mkuser( 'nvms-acc-o', 'um_custom_role_1', 'Iný', 'Dobrovoľník' );
$coord = $mkuser( 'nvms-acc-c', 'um_custom_role_2' );

$posts = array();
$day   = function ( $offset ) {
	return gmdate( 'Ymd', time() + $offset * DAY_IN_SECONDS );
};
$mk = function ( $title, $status, array $meta, array $volunteers ) use ( &$posts ) {
	$id = wp_insert_post( array( 'post_type' => 'ponuka', 'post_title' => $title, 'post_status' => $status ) );
	foreach ( $meta as $k => $v ) {
		update_post_meta( $id, $k, $v );
	}
	update_post_meta( $id, 'dobrovolnici', array_map( 'strval', $volunteers ) ); // also records feedback rows (signups.php)
	$posts[] = $id;
	return $id;
};
$org = wp_insert_post( array( 'post_type' => 'organizacia', 'post_title' => 'Acc Org', 'post_status' => 'publish' ) );

$open      = $mk( 'Acc Open', 'publish', array( 'do' => $day( 30 ), 'organizacia' => array( (string) $org ), 'coordinator_name' => 'Jana K', 'coordinator_email' => 'k@example.com' ), array( $vol, $other ) );
$nodate    = $mk( 'Acc Nodate', 'publish', array(), array( $vol ) );
$event     = $mk( 'Acc Event', 'draft', array( 'do' => $day( -30 ), 'konanie_od' => $day( 10 ) ), array( $vol ) );
$closed    = $mk( 'Acc Closed', 'draft', array( 'do' => $day( -30 ) ), array( $vol ) );
$eventpast = $mk( 'Acc Eventpast', 'publish', array( 'konanie_do' => $day( -20 ) ), array( $vol ) );
$notmine   = $mk( 'Acc Notmine', 'publish', array(), array( $other ) );

$titles = function ( array $list ) {
	return array_map( 'get_the_title', $list );
};

try {
	// Data.
	assert( nvms_is_volunteer( get_userdata( $vol ) ) && ! nvms_is_volunteer( get_userdata( $coord ) ), 'role check' );
	$l = nvms_user_ponuky( $vol );
	assert( array( 'Acc Event', 'Acc Open', 'Acc Nodate' ) === $titles( $l['current'] ), 'current: ' . implode( ',', $titles( $l['current'] ) ) );
	assert( array( 'Acc Eventpast', 'Acc Closed' ) === $titles( $l['past'] ), 'past: ' . implode( ',', $titles( $l['past'] ) ) );
	ok( 'signups split into Aktuálne / Minulé (event date, status), sorted, other users excluded' );

	assert( 'none' === nvms_feedback_status( $vol, $closed )['state'], 'not sent' );
	$wpdb->update( $t, array( 'sent_at' => current_time( 'mysql', true ) ), array( 'user_id' => $vol, 'ponuka_id' => $closed ) );
	$fb    = nvms_feedback_status( $vol, $closed );
	$token = $wpdb->get_var( $wpdb->prepare( "SELECT token FROM $t WHERE user_id=%d AND ponuka_id=%d", $vol, $closed ) );
	assert( 'open' === $fb['state'] && false !== strpos( $fb['url'], $token ), 'open with token link' );
	$wpdb->update( $t, array( 'responded_at' => current_time( 'mysql', true ) ), array( 'user_id' => $vol, 'ponuka_id' => $closed ) );
	assert( 'done' === nvms_feedback_status( $vol, $closed )['state'], 'answered' );
	ok( 'feedback state: none → Ohodnotiť (token link) → Ohodnotené' );

	assert( 43 === nvms_profile_completeness( $vol ), 'names + email = 3/7, got ' . nvms_profile_completeness( $vol ) );
	ok( 'profile completeness counts 7 items' );

	echo "ALL OK\n";
} finally {
	foreach ( $posts as $id ) {
		$wpdb->delete( $t, array( 'ponuka_id' => $id ) );
		wp_delete_post( $id, true );
	}
	wp_delete_post( $org, true );
	foreach ( $users as $u ) {
		if ( get_userdata( $u ) ) {
			is_multisite() ? wpmu_delete_user( $u ) : wp_delete_user( $u );
		}
	}
	update_option( 'nvms_account_enabled', $opt_enabled );
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `T account.php`
Expected: fatal `Call to undefined function nvms_is_volunteer()`.

- [ ] **Step 3: Implement** — create `includes/account-data.php`:

```php
<?php
/**
 * Volunteer account: data helpers (no output, no side effects except nvms_remove_volunteer).
 */

defined( 'ABSPATH' ) || exit;

const NVMS_VOLUNTEER_ROLE   = 'um_custom_role_1';
const NVMS_GENDERS          = array( 'muž', 'žena', 'iné', 'nechcem uviesť' ); // same options as the UM registration form
const NVMS_OKRESY           = array( 'Bratislava I', 'Bratislava II', 'Bratislava III', 'Bratislava IV', 'Bratislava V', 'Malacky', 'Pezinok', 'Senec', 'iné' );
const NVMS_NEWSLETTER_LABEL = 'Súhlasím so zasielaním noviniek'; // UM stores the checkbox as array( label )
const NVMS_OBLASTI_FIELD    = 'field_65b38234a880e'; // ACF select "oblasti_dobrovolnictva" on ponuka

function nvms_is_volunteer( $user = null ) {
	$user = $user ? $user : wp_get_current_user();
	return $user instanceof WP_User && in_array( NVMS_VOLUNTEER_ROLE, (array) $user->roles, true );
}

/** Sort date (Ymd): event start, else event end, else signup deadline. */
function nvms_ponuka_date( $id ) {
	foreach ( array( 'konanie_od', 'konanie_do', 'do' ) as $key ) {
		$v = (string) get_post_meta( $id, $key, true );
		if ( '' !== $v ) {
			return $v;
		}
	}
	return '';
}

/**
 * Event date set → current until it passes (any status: the archive job drafts ponuky when signups close).
 * No event date → current while published.
 */
function nvms_ponuka_is_current( $id ) {
	$event = (string) get_post_meta( $id, 'konanie_do', true );
	if ( '' === $event ) {
		$event = (string) get_post_meta( $id, 'konanie_od', true );
	}
	if ( '' !== $event ) {
		return $event >= current_time( 'Ymd' );
	}
	return 'publish' === get_post_status( $id );
}

/** @return array{current: WP_Post[], past: WP_Post[]} */
function nvms_user_ponuky( $user_id ) {
	global $wpdb;
	$user_id = (int) $user_id;
	// LIKE is only a prefilter (serialized array); exact membership checked below.
	$ids = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT DISTINCT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID
			WHERE p.post_type = 'ponuka' AND p.post_status NOT IN ('trash','auto-draft') AND m.meta_key = 'dobrovolnici'
			AND ( m.meta_value LIKE %s OR m.meta_value LIKE %s )",
			'%' . $wpdb->esc_like( '"' . $user_id . '"' ) . '%',
			'%' . $wpdb->esc_like( 'i:' . $user_id . ';' ) . '%'
		)
	);
	$out = array( 'current' => array(), 'past' => array() );
	foreach ( $ids as $id ) {
		if ( in_array( $user_id, nvms_ids( get_post_meta( $id, 'dobrovolnici', true ) ), true ) ) {
			$out[ nvms_ponuka_is_current( $id ) ? 'current' : 'past' ][] = get_post( $id );
		}
	}
	usort(
		$out['current'],
		function ( $a, $b ) {
			return strcmp( nvms_ponuka_date( $a->ID ) ?: '99999999', nvms_ponuka_date( $b->ID ) ?: '99999999' );
		}
	);
	usort(
		$out['past'],
		function ( $a, $b ) {
			return strcmp( nvms_ponuka_date( $b->ID ), nvms_ponuka_date( $a->ID ) );
		}
	);
	return $out;
}

/** @return array{state: string, url?: string} none = no email sent yet, open = can rate, done = answered. */
function nvms_feedback_status( $user_id, $ponuka_id ) {
	global $wpdb;
	$t   = nvms_table();
	$row = $wpdb->get_row( $wpdb->prepare( "SELECT token, sent_at, responded_at FROM $t WHERE user_id = %d AND ponuka_id = %d", $user_id, $ponuka_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	if ( ! $row || ! $row->sent_at ) {
		return array( 'state' => 'none' );
	}
	if ( $row->responded_at ) {
		return array( 'state' => 'done' );
	}
	return array(
		'state' => 'open',
		'url'   => add_query_arg( 't', $row->token, get_permalink( (int) get_option( 'nvms_page_id' ) ) ),
	);
}

/** Choices of the existing ponuka field, so volunteer interests and ponuky share one list (BDC edits it in ACF). */
function nvms_oblasti_choices() {
	$field   = function_exists( 'acf_get_field' ) ? acf_get_field( NVMS_OBLASTI_FIELD ) : null;
	$choices = $field && ! empty( $field['choices'] ) ? array_keys( (array) $field['choices'] ) : array();
	return array_values( (array) apply_filters( 'nvms_oblasti_choices', $choices ) );
}

/** 0–100: first name, last name, email, phone, gender, ≥1 oblasť, okres. */
function nvms_profile_completeness( $user_id ) {
	$u = get_userdata( $user_id );
	if ( ! $u ) {
		return 0;
	}
	$items = array(
		$u->first_name,
		$u->last_name,
		$u->user_email,
		get_user_meta( $user_id, 'telephone', true ),
		get_user_meta( $user_id, 'volunteer_gender', true ),
		array_filter( (array) get_user_meta( $user_id, 'nvms_oblasti', true ) ),
		get_user_meta( $user_id, 'nvms_okres', true ),
	);
	return (int) round( 100 * count( array_filter( $items ) ) / count( $items ) );
}

/** Removes the volunteer from a ponuka and drops their not-yet-sent feedback email. False if not signed up. */
function nvms_remove_volunteer( $ponuka_id, $user_id ) {
	global $wpdb;
	$ids = nvms_ids( get_post_meta( $ponuka_id, 'dobrovolnici', true ) );
	if ( ! in_array( (int) $user_id, $ids, true ) ) {
		return false;
	}
	update_post_meta( $ponuka_id, 'dobrovolnici', array_map( 'strval', array_values( array_diff( $ids, array( (int) $user_id ) ) ) ) ); // ACF user field format
	$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . nvms_table() . ' WHERE user_id = %d AND ponuka_id = %d AND sent_at IS NULL', $user_id, $ponuka_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	return true;
}
```

In `neziskovky-dobrovolnici.php`, after `require_once NVMS_DIR . 'includes/feedback-page.php';` add:

```php
require_once NVMS_DIR . 'includes/account-data.php';
```

In `tests/integration/stub-post-types.php`, after the `um_custom_role_2` block add:

```php
		if ( ! get_role( 'um_custom_role_1' ) ) {
			add_role( 'um_custom_role_1', 'Volunteer', array( 'read' => true ) );
		}
```

In `.github/workflows/deploy.yml`, replace the `run:` line of the integration step (line 72) with:

```yaml
        run: |
          for f in run.php account.php; do
            WP_LOAD="$PWD/wp/wp-load.php" php -d zend.assertions=1 -d assert.exception=1 wp/wp-content/plugins/neziskovky-dobrovolnici/tests/integration/$f
          done
```

(`run:` with a multi-line `for` loop: bash in GitHub Actions uses `-e`, so the first failing suite fails the step.)

- [ ] **Step 4: Run tests**

Run: `T account.php` → Expected: 3 ✓ lines + `ALL OK`.
Run: `T run.php` → Expected: `ALL OK`.
Run: `"$PHP" -l includes/account-data.php` → `No syntax errors`.

- [ ] **Step 5: Commit**

```bash
git add includes/account-data.php neziskovky-dobrovolnici.php tests/integration/account.php tests/integration/stub-post-types.php .github/workflows/deploy.yml
git commit -m "Account data helpers: user's ponuky (current/past), feedback state, completeness"
```

---

### Task 2: Feedback page rating chooser (link without `r`)

**Files:**
- Modify: `includes/feedback-page.php` (`nvms_render_feedback`, after the `if ( $done ) { … }` block)
- Test: `tests/integration/run.php`

**Interfaces:**
- Consumes: `nvms_ratings(): array<int,string>`, `nvms_get_by_token()`.
- Produces: `/spatna-vazba/?t=TOKEN` (no `r`) renders links `?t=TOKEN&r=N` for each rating.

- [ ] **Step 1: Write the failing test** — in `tests/integration/run.php`, after the line `assert( false !== strpos( nvms_render_feedback(), 'neplatný' ), 'invalid token' );` insert:

```php
	$_GET = array( 't' => $r0->token );
	$html = nvms_render_feedback();
	assert( false !== strpos( $html, 'Ako hodnotíte' ) && false !== strpos( $html, 'r=1' ), 'rating chooser without r' );
```

- [ ] **Step 2: Run** `T run.php` → Expected: AssertionError `rating chooser without r`.

- [ ] **Step 3: Implement** — in `nvms_render_feedback()`, directly after the closing `}` of `if ( $done ) { … }` insert:

```php
	if ( -1 === $rating ) { // opened from the volunteer account ("Ohodnotiť"): pick the rating first
		$html = '<h2>' . esc_html__( 'Ako hodnotíte svoju dobrovoľnícku skúsenosť?', 'neziskovky-dobrovolnici' ) . '</h2><ul class="nvms-rate">';
		foreach ( nvms_ratings() as $value => $label ) {
			$html .= '<li><a href="' . esc_url( add_query_arg( array( 't' => $token, 'r' => $value ) ) ) . '">' . esc_html( $label ) . '</a></li>';
		}
		return $html . '</ul>';
	}
```

- [ ] **Step 4: Run** `T run.php` → `ALL OK`; `T account.php` → `ALL OK`.

- [ ] **Step 5: Commit**

```bash
git add includes/feedback-page.php tests/integration/run.php
git commit -m "Feedback page: rating chooser when opened without a rating"
```

---

### Task 3: Account page, rendering, routing

**Files:**
- Create: `includes/account.php`
- Modify: `neziskovky-dobrovolnici.php` (require, activation, lazy install)
- Modify: `includes/db.php:8` (`NVMS_DB_VERSION` → `'2'`)
- Test: `tests/integration/account.php`

**Interfaces:**
- Consumes: Task 1 helpers; `nvms_offers_url()` (feedback-page.php); `NVMS_COLOR_BRAND` (email.php); `nvms_profile_state()` from Task 5 — **guard with `function_exists`** so this task works before Task 5.
- Produces:
  - `nvms_maybe_create_account_page(): void` (option `nvms_account_page_id`)
  - `nvms_account_url( string $tab = '' ): string`
  - `nvms_account_enabled(): bool`
  - `nvms_is_account_page(): bool`
  - `nvms_render_account(): string` (shortcode `[nvms_ucet]`)
  - Form contract used by Tasks 4–6: `POST nvms_account=withdraw|profile|delete`, `_wpnonce` for action `nvms_<action>`, `ponuka_id`, profile field names `first_name,last_name,user_email,telephone,volunteer_gender,oblasti[],okres,newsletter`, delete field `confirm_email`.
  - Notices from `?nvms_msg=withdrawn|withdraw_invalid|expired|saved|delete_invalid|deleted` (+ `nvms_p` = ponuka ID).

- [ ] **Step 1: Write the failing test** — in `tests/integration/account.php`, insert before `echo "ALL OK\n";`:

```php
	// Page + rendering.
	assert( (bool) get_permalink( get_option( 'nvms_account_page_id' ) ), 'account page created' );
	assert( false !== strpos( nvms_account_url( 'profil' ), 'tab=profil' ), 'url helper' );
	wp_set_current_user( $vol );
	$_GET = array();
	$html = nvms_render_account();
	foreach ( array( 'Mária Nová', 'Acc Open', 'Acc Event', 'Zrušiť prihlásenie', 'Jana K', 'k@example.com', 'Acc Org', 'Aktuálne (3)', 'Minulé (2)', 'Doplniť profil' ) as $needle ) {
		assert( false !== strpos( $html, $needle ), "current view has $needle" );
	}
	assert( false === strpos( $html, 'Acc Closed' ) && false === strpos( $html, 'Acc Notmine' ), 'current view excludes past + others' );
	$_GET = array( 'view' => 'past' );
	$html = nvms_render_account();
	assert( false !== strpos( $html, 'Acc Closed' ) && false !== strpos( $html, 'Ohodnotené' ) && false === strpos( $html, 'Zrušiť prihlásenie' ), 'past view' );
	wp_set_current_user( $coord );
	assert( false !== strpos( nvms_render_account(), 'administrácie' ), 'coordinator pointed to wp-admin' );
	wp_set_current_user( 0 );
	$_GET = array( 'nvms_msg' => 'deleted' );
	assert( false !== strpos( nvms_render_account(), 'Váš účet bol zrušený' ), 'logged-out deleted notice' );
	$_GET = array();
	ok( 'account page: sidebar card, current/past lists, coordinator contact, non-volunteers redirected to admin' );
```

- [ ] **Step 2: Run** `T account.php` → Expected: AssertionError `account page created` (or undefined function).

- [ ] **Step 3: Implement** — create `includes/account.php`:

```php
<?php
/**
 * Volunteer account page "Môj účet": shortcode [nvms_ucet], sidebar + tabs (?tab=ponuky|profil, ?view=current|past).
 * Login redirect and menu label only when option nvms_account_enabled is on.
 */

defined( 'ABSPATH' ) || exit;

function nvms_maybe_create_account_page() {
	if ( get_post( (int) get_option( 'nvms_account_page_id' ) ) ) {
		return;
	}
	$existing = get_page_by_path( 'moj-ucet' );
	$id       = $existing ? $existing->ID : wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_title'   => 'Môj účet',
			'post_name'    => 'moj-ucet',
			'post_content' => '[nvms_ucet]',
		)
	);
	if ( $id && ! is_wp_error( $id ) ) {
		update_option( 'nvms_account_page_id', $id );
	}
}

function nvms_account_url( $tab = '' ) {
	$url = (string) get_permalink( (int) get_option( 'nvms_account_page_id' ) );
	return $url && $tab ? add_query_arg( 'tab', $tab, $url ) : $url;
}

function nvms_account_enabled() {
	return (bool) get_option( 'nvms_account_enabled' );
}

function nvms_is_account_page() {
	$id = (int) get_option( 'nvms_account_page_id' );
	return $id && is_page( $id ); // is_page( 0 ) would match every page
}

add_shortcode(
	'nvms_ucet',
	function () {
		$c = sanitize_hex_color( get_option( 'nvms_color_brand', NVMS_COLOR_BRAND ) ) ?: NVMS_COLOR_BRAND;
		wp_register_style( 'nvms-account', false, array(), NVMS_VERSION );
		wp_enqueue_style( 'nvms-account' );
		wp_add_inline_style( 'nvms-account', str_replace( 'BRAND', $c, nvms_account_css() ) );
		return nvms_render_account();
	}
);

function nvms_account_css() {
	return '.nvms-acc{display:flex;gap:32px;max-width:1100px;margin:0 auto;padding:40px 20px;align-items:flex-start}'
		. '.nvms-acc-side{flex:0 0 240px;background:#f6f7f9;border-radius:8px;padding:20px 0}'
		. '.nvms-acc-card{text-align:center;padding:0 16px 16px;border-bottom:1px solid #e3e3e3}.nvms-acc-card strong,.nvms-acc-card small{display:block}'
		. '.nvms-acc-avatar{width:64px;height:64px;border-radius:50%;background:BRAND;color:#fff;display:flex;align-items:center;justify-content:center;font-size:22px;font-weight:700;margin:0 auto 8px}'
		. '.nvms-acc-bar{height:6px;background:#e3e3e3;border-radius:3px;margin:8px 0 4px}.nvms-acc-bar i{display:block;height:6px;background:BRAND;border-radius:3px}'
		. '.nvms-acc-side ul{list-style:none;margin:12px 0 0;padding:0}.nvms-acc-side li a{display:block;padding:10px 20px;color:inherit;text-decoration:none;border-left:3px solid transparent}'
		. '.nvms-acc-side li a.on{background:#fff;border-left-color:BRAND;font-weight:600}'
		. '.nvms-acc-main{flex:1;min-width:0}.nvms-acc-pills a{display:inline-block;padding:4px 12px;border-radius:16px;background:#eee;color:inherit;text-decoration:none;margin-right:6px}.nvms-acc-pills a.on{background:BRAND;color:#fff}'
		. '.nvms-acc-row{display:flex;justify-content:space-between;gap:16px;border:1px solid #e6e6e6;border-radius:8px;padding:14px 16px;margin:12px 0}.nvms-acc-row small{display:block;color:#666}'
		. '.nvms-acc-act{align-self:center;white-space:nowrap}.nvms-acc-act form{margin:0}'
		. '.nvms-acc-btn{display:inline-block;border:1px solid BRAND;color:BRAND;background:#fff;padding:6px 12px;border-radius:6px;cursor:pointer;text-decoration:none;font:inherit}.nvms-acc-btn-f{background:BRAND;color:#fff}'
		. '.nvms-acc-ok{color:#2a8a3a}.nvms-acc-err{color:#b00020;display:block}.nvms-notice{background:#eef7ee;border-left:4px solid #2a8a3a;padding:10px 14px}'
		. '.nvms-acc-main label{display:block;font-weight:600;margin-bottom:4px}.nvms-acc-main fieldset label{display:inline-block;font-weight:400;margin:0 16px 6px 0}'
		. '.nvms-acc-main input[type=text],.nvms-acc-main input[type=email],.nvms-acc-main input[type=tel],.nvms-acc-main select{width:100%;max-width:420px;box-sizing:border-box;padding:8px}'
		. '.nvms-acc-main fieldset{border:0;padding:0;margin:0 0 16px}.nvms-acc-danger{margin-top:40px;padding-top:20px;border-top:1px solid #e3e3e3}'
		. '@media(max-width:767px){.nvms-acc{flex-direction:column;gap:16px;padding:20px 12px}.nvms-acc-side{flex:none;width:100%;padding:0;background:none}.nvms-acc-card{display:none}'
		. '.nvms-acc-side ul{display:flex;overflow-x:auto;margin:0;border-bottom:1px solid #e3e3e3}.nvms-acc-side li a{border-left:0;border-bottom:3px solid transparent;white-space:nowrap;padding:10px 14px}'
		. '.nvms-acc-side li a.on{border-bottom-color:BRAND;background:none}.nvms-acc-row{flex-direction:column}}';
}

/* ---------- Routing ---------- */

add_action(
	'template_redirect',
	function () {
		if ( ! nvms_is_account_page() ) {
			return;
		}
		nocache_headers(); // per-user content
		if ( is_user_logged_in() || ! empty( $_GET['nvms_msg'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		$login = function_exists( 'um_get_core_page' ) ? um_get_core_page( 'login' ) : wp_login_url();
		wp_safe_redirect( add_query_arg( 'redirect_to', rawurlencode( nvms_account_url() ), $login ) );
		exit;
	}
);

add_filter(
	'wp_robots',
	function ( $robots ) {
		if ( nvms_is_account_page() ) {
			$robots['noindex'] = true;
		}
		return $robots;
	}
);

/* ---------- Rendering ---------- */

function nvms_account_notice() {
	// phpcs:disable WordPress.Security.NonceVerification -- display only.
	$msg = sanitize_key( wp_unslash( $_GET['nvms_msg'] ?? '' ) );
	$pid = absint( $_GET['nvms_p'] ?? 0 );
	// phpcs:enable
	$map = array(
		'withdrawn'        => 'Boli ste odhlásený/á z ponuky „%s“.',
		'withdraw_invalid' => 'Z tejto ponuky sa už nedá odhlásiť.',
		'expired'          => 'Platnosť formulára vypršala, skúste znova.',
		'saved'            => 'Profil uložený.',
		'delete_invalid'   => 'Zadaný e-mail nesúhlasí, účet nebol zrušený.',
		'deleted'          => 'Váš účet bol zrušený.',
	);
	if ( ! isset( $map[ $msg ] ) ) {
		return '';
	}
	return '<p class="nvms-notice" role="status">' . esc_html( sprintf( $map[ $msg ], $pid ? get_the_title( $pid ) : '' ) ) . '</p>';
}

function nvms_render_account() {
	$user = wp_get_current_user();
	if ( ! $user->exists() ) {
		return nvms_account_notice() . '<p><a href="' . esc_url( home_url( '/' ) ) . '">Späť na úvodnú stránku</a></p>';
	}
	if ( ! nvms_is_volunteer( $user ) ) {
		return '<p>Táto stránka je určená dobrovoľníkom. <a href="' . esc_url( admin_url() ) . '">Prejsť do administrácie</a></p>';
	}
	$tab  = 'profil' === ( $_GET['tab'] ?? '' ) ? 'profil' : 'ponuky'; // phpcs:ignore WordPress.Security.NonceVerification
	$main = 'profil' === $tab ? nvms_render_profile_tab( $user ) : nvms_render_ponuky_tab( $user );
	return '<div class="nvms-acc">' . nvms_render_sidebar( $user, $tab ) . '<div class="nvms-acc-main">' . nvms_account_notice() . $main . '</div></div>';
}

function nvms_render_sidebar( $user, $tab ) {
	$pct      = nvms_profile_completeness( $user->ID );
	$initials = mb_strtoupper( mb_substr( $user->first_name, 0, 1 ) . mb_substr( $user->last_name, 0, 1 ) );
	$gender   = get_user_meta( $user->ID, 'volunteer_gender', true );
	$label    = 'žena' === $gender ? 'Dobrovoľníčka' : ( 'muž' === $gender ? 'Dobrovoľník' : 'Dobrovoľník/čka' );
	$name     = trim( $user->first_name . ' ' . $user->last_name );
	$links    = array(
		array( nvms_account_url( 'ponuky' ), 'Moje ponuky', 'ponuky' === $tab ),
		array( nvms_account_url( 'profil' ), 'Môj profil', 'profil' === $tab ),
		array( nvms_offers_url(), 'Hľadať ponuky', false ),
		array( wp_logout_url( home_url( '/' ) ), 'Odhlásiť sa', false ),
	);
	ob_start();
	?>
	<nav class="nvms-acc-side" aria-label="Môj účet">
		<div class="nvms-acc-card">
			<div class="nvms-acc-avatar" aria-hidden="true"><?php echo esc_html( $initials ? $initials : '?' ); ?></div>
			<strong><?php echo esc_html( $name ? $name : $user->display_name ); ?></strong>
			<small><?php echo esc_html( $label . ' od ' . mysql2date( 'Y', $user->user_registered ) ); ?></small>
			<?php if ( $pct < 100 ) : ?>
				<div class="nvms-acc-bar" role="progressbar" aria-valuenow="<?php echo (int) $pct; ?>" aria-valuemin="0" aria-valuemax="100"><i style="width:<?php echo (int) $pct; ?>%"></i></div>
				<small>Profil vyplnený na <?php echo (int) $pct; ?> % · <a href="<?php echo esc_url( nvms_account_url( 'profil' ) ); ?>">Doplniť profil →</a></small>
			<?php endif; ?>
		</div>
		<ul>
			<?php foreach ( $links as $link ) : ?>
				<?php if ( $link[0] ) : ?>
					<li><a href="<?php echo esc_url( $link[0] ); ?>"<?php echo $link[2] ? ' class="on" aria-current="page"' : ''; ?>><?php echo esc_html( $link[1] ); ?></a></li>
				<?php endif; ?>
			<?php endforeach; ?>
		</ul>
	</nav>
	<?php
	return ob_get_clean();
}

function nvms_render_ponuky_tab( $user ) {
	$list = nvms_user_ponuky( $user->ID );
	$view = 'past' === ( $_GET['view'] ?? '' ) ? 'past' : 'current'; // phpcs:ignore WordPress.Security.NonceVerification
	$html = '<h2>Moje ponuky</h2><p class="nvms-acc-pills">';
	foreach ( array( 'current' => 'Aktuálne', 'past' => 'Minulé' ) as $key => $label ) {
		$html .= sprintf(
			'<a href="%s"%s>%s (%d)</a>',
			esc_url( add_query_arg( 'view', $key, nvms_account_url( 'ponuky' ) ) ),
			$key === $view ? ' class="on" aria-current="page"' : '',
			esc_html( $label ),
			count( $list[ $key ] )
		);
	}
	$html .= '</p>';
	if ( ! $list[ $view ] ) {
		$html .= '<p>' . esc_html( 'current' === $view ? 'Zatiaľ ste sa neprihlásili na žiadnu aktuálnu ponuku.' : 'Zatiaľ tu nič nie je.' ) . '</p>';
		if ( 'current' === $view && nvms_offers_url() ) {
			$html .= '<p><a class="nvms-acc-btn nvms-acc-btn-f" href="' . esc_url( nvms_offers_url() ) . '">Pozrieť dobrovoľnícke ponuky</a></p>';
		}
		return $html;
	}
	foreach ( $list[ $view ] as $ponuka ) {
		$html .= nvms_render_ponuka_row( $ponuka, $user->ID, 'current' === $view );
	}
	return $html;
}

function nvms_format_ymd( $ymd ) {
	$d = DateTime::createFromFormat( 'Ymd', (string) $ymd );
	return $d ? $d->format( 'j. n. Y' ) : '';
}

function nvms_render_ponuka_row( $ponuka, $user_id, $current ) {
	$id    = $ponuka->ID;
	$title = get_the_title( $ponuka );
	$orgs  = nvms_ids( get_post_meta( $id, 'organizacia', true ) );
	$od    = nvms_format_ymd( get_post_meta( $id, 'konanie_od', true ) );
	$do    = nvms_format_ymd( get_post_meta( $id, 'konanie_do', true ) );
	$until = nvms_format_ymd( get_post_meta( $id, 'do', true ) );
	if ( $od || $do ) {
		$when = 'Termín: ' . implode( ' – ', array_filter( array( $od, $do ) ) );
	} elseif ( $until ) {
		$when = 'Prihlasovanie do ' . $until;
	} else {
		$when = 'Priebežne';
	}
	$meta  = array_filter( array( $orgs ? get_the_title( $orgs[0] ) : '', $when ) );
	$cname = (string) get_post_meta( $id, 'coordinator_name', true );
	$cmail = sanitize_email( (string) get_post_meta( $id, 'coordinator_email', true ) );
	$link  = 'publish' === $ponuka->post_status ? get_permalink( $ponuka ) : ''; // drafts are not viewable
	ob_start();
	?>
	<div class="nvms-acc-row">
		<div>
			<strong><?php echo $link ? '<a href="' . esc_url( $link ) . '">' . esc_html( $title ) . '</a>' : esc_html( $title ); ?></strong>
			<small><?php echo esc_html( implode( ' · ', $meta ) ); ?></small>
			<?php if ( $current && ( $cname || $cmail ) ) : ?>
				<small>Koordinátor: <?php echo esc_html( $cname ); ?><?php echo $cmail ? ' · <a href="mailto:' . esc_attr( $cmail ) . '">' . esc_html( $cmail ) . '</a>' : ''; ?></small>
			<?php endif; ?>
		</div>
		<div class="nvms-acc-act">
			<?php if ( $current ) : ?>
				<form method="post" onsubmit="return confirm(<?php echo esc_attr( wp_json_encode( 'Naozaj chcete zrušiť prihlásenie na ponuku „' . $title . '“?' ) ); ?>)">
					<?php wp_nonce_field( 'nvms_withdraw', '_wpnonce', false ); ?>
					<input type="hidden" name="nvms_account" value="withdraw">
					<input type="hidden" name="ponuka_id" value="<?php echo (int) $id; ?>">
					<button type="submit" class="nvms-acc-btn">Zrušiť prihlásenie</button>
				</form>
			<?php else : ?>
				<?php $fb = nvms_feedback_status( $user_id, $id ); ?>
				<?php if ( 'open' === $fb['state'] ) : ?>
					<a class="nvms-acc-btn nvms-acc-btn-f" href="<?php echo esc_url( $fb['url'] ); ?>">Ohodnotiť</a>
				<?php elseif ( 'done' === $fb['state'] ) : ?>
					<span class="nvms-acc-ok">✓ Ohodnotené</span>
				<?php endif; ?>
			<?php endif; ?>
		</div>
	</div>
	<?php
	return ob_get_clean();
}

function nvms_render_profile_tab( $user ) {
	$state = function_exists( 'nvms_profile_state' ) ? nvms_profile_state() : array( 'errors' => array(), 'input' => array() );
	$err   = $state['errors'];
	$v     = $state['input'] ? $state['input'] : array(
		'first_name'       => $user->first_name,
		'last_name'        => $user->last_name,
		'user_email'       => $user->user_email,
		'telephone'        => (string) get_user_meta( $user->ID, 'telephone', true ),
		'volunteer_gender' => (string) get_user_meta( $user->ID, 'volunteer_gender', true ),
		'oblasti'          => array_filter( (array) get_user_meta( $user->ID, 'nvms_oblasti', true ) ),
		'okres'            => (string) get_user_meta( $user->ID, 'nvms_okres', true ),
		'newsletter'       => (bool) get_user_meta( $user->ID, 'newsletter', true ),
	);
	$error = function ( $key ) use ( $err ) {
		return isset( $err[ $key ] ) ? '<small class="nvms-acc-err" id="nvms-' . esc_attr( $key ) . '-err">' . esc_html( $err[ $key ] ) . '</small>' : '';
	};
	$input = function ( $key, $label, $type = 'text' ) use ( $v, $err, $error ) {
		return sprintf(
			'<p><label for="nvms-%1$s">%2$s</label><input id="nvms-%1$s" type="%3$s" name="%1$s" value="%4$s" required%5$s>%6$s</p>',
			esc_attr( $key ),
			esc_html( $label ),
			esc_attr( $type ),
			esc_attr( $v[ $key ] ),
			isset( $err[ $key ] ) ? ' aria-invalid="true" aria-describedby="nvms-' . esc_attr( $key ) . '-err"' : '',
			$error( $key )
		);
	};
	$reset = function_exists( 'um_get_core_page' ) ? um_get_core_page( 'password-reset' ) : wp_lostpassword_url();
	ob_start();
	?>
	<h2>Môj profil</h2>
	<form method="post" class="nvms-acc-profile">
		<?php wp_nonce_field( 'nvms_profile', '_wpnonce', false ); ?>
		<input type="hidden" name="nvms_account" value="profile">
		<?php
		echo $input( 'first_name', 'Meno' ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in $input
		echo $input( 'last_name', 'Priezvisko' ); // phpcs:ignore WordPress.Security.EscapeOutput
		echo $input( 'user_email', 'E-mail', 'email' ); // phpcs:ignore WordPress.Security.EscapeOutput
		echo $input( 'telephone', 'Telefón', 'tel' ); // phpcs:ignore WordPress.Security.EscapeOutput
		?>
		<p><label for="nvms-gender">Pohlavie</label>
			<select id="nvms-gender" name="volunteer_gender">
				<option value="">—</option>
				<?php foreach ( NVMS_GENDERS as $g ) : ?>
					<option value="<?php echo esc_attr( $g ); ?>"<?php selected( $v['volunteer_gender'], $g ); ?>><?php echo esc_html( $g ); ?></option>
				<?php endforeach; ?>
			</select></p>
		<?php if ( nvms_oblasti_choices() ) : ?>
			<fieldset><legend><strong>Čo vás zaujíma</strong></legend>
				<?php foreach ( nvms_oblasti_choices() as $o ) : ?>
					<label><input type="checkbox" name="oblasti[]" value="<?php echo esc_attr( $o ); ?>"<?php checked( in_array( $o, $v['oblasti'], true ) ); ?>> <?php echo esc_html( $o ); ?></label>
				<?php endforeach; ?>
			</fieldset>
		<?php endif; ?>
		<p><label for="nvms-okres">Kde chcete pomáhať</label>
			<select id="nvms-okres" name="okres">
				<option value="">—</option>
				<?php foreach ( NVMS_OKRESY as $o ) : ?>
					<option value="<?php echo esc_attr( $o ); ?>"<?php selected( $v['okres'], $o ); ?>><?php echo esc_html( $o ); ?></option>
				<?php endforeach; ?>
			</select></p>
		<p><label style="font-weight:400"><input type="checkbox" name="newsletter" value="1"<?php checked( $v['newsletter'] ); ?>> <?php echo esc_html( NVMS_NEWSLETTER_LABEL ); ?></label></p>
		<p><button type="submit" class="nvms-acc-btn nvms-acc-btn-f">Uložiť</button> &nbsp; <a href="<?php echo esc_url( $reset ); ?>">Zmeniť heslo</a></p>
	</form>

	<section class="nvms-acc-danger">
		<h3>Zrušiť účet</h3>
		<p>Účet a vaše prihlásenia na ponuky sa natrvalo vymažú. Pre potvrdenie zadajte svoj e-mail.</p>
		<form method="post" onsubmit="return confirm('Naozaj chcete natrvalo zrušiť svoj účet?')">
			<?php wp_nonce_field( 'nvms_delete', '_wpnonce', false ); ?>
			<input type="hidden" name="nvms_account" value="delete">
			<p><label for="nvms-confirm">E-mail</label><input id="nvms-confirm" type="email" name="confirm_email" required autocomplete="off"></p>
			<p><button type="submit" class="nvms-acc-btn">Zrušiť účet</button></p>
		</form>
	</section>
	<?php
	return ob_get_clean();
}
```

In `neziskovky-dobrovolnici.php`:
- after `require_once NVMS_DIR . 'includes/account-data.php';` add `require_once NVMS_DIR . 'includes/account.php';`
- in `nvms_activate()` after `nvms_maybe_create_page();` add `nvms_maybe_create_account_page();`
- in the lazy-install `init` closure after `nvms_maybe_create_page();` add `nvms_maybe_create_account_page();`

In `includes/db.php:8` change `const NVMS_DB_VERSION = '1';` to `const NVMS_DB_VERSION = '2'; // 2: account page`.

- [ ] **Step 4: Run** `T account.php` → 4 ✓ + `ALL OK`; `T run.php` → `ALL OK`; `"$PHP" -l includes/account.php`.

- [ ] **Step 5: Commit**

```bash
git add includes/account.php includes/db.php neziskovky-dobrovolnici.php tests/integration/account.php
git commit -m "Account page Môj účet: sidebar, Moje ponuky (current/past), profile form, routing"
```

---

### Task 4: Withdraw

**Files:**
- Create: `includes/account-actions.php`
- Modify: `neziskovky-dobrovolnici.php` (require)
- Test: `tests/integration/account.php`

**Interfaces:**
- Consumes: `nvms_ponuka_is_current`, `nvms_remove_volunteer`, `nvms_is_volunteer`, `nvms_account_url`.
- Produces:
  - `nvms_withdraw( int $user_id, int $ponuka_id ): string` → `'withdrawn'|'withdraw_invalid'`
  - `nvms_notify_withdraw( int $user_id, int $ponuka_id ): void`
  - `nvms_account_handle_post(): void` on `init` priority 20 (router; Tasks 5–6 add branches)
  - `nvms_account_redirect( string $url ): void` (redirect + exit)

- [ ] **Step 1: Write the failing test** — insert before `echo "ALL OK\n";`:

```php
	// Withdraw.
	$_SERVER['REQUEST_METHOD'] = 'POST';
	$post = function ( array $data ) use ( &$redirect ) {
		$redirect = '';
		$_POST    = $data;
		try {
			nvms_account_handle_post();
		} catch ( Exception $e ) {
			assert( 'redirect' === $e->getMessage() );
		}
		return $redirect;
	};
	wp_set_current_user( $vol );
	$n   = count( $mails );
	$loc = $post( array( 'nvms_account' => 'withdraw', 'ponuka_id' => (string) $open, '_wpnonce' => wp_create_nonce( 'nvms_withdraw' ) ) );
	assert( false !== strpos( $loc, 'nvms_msg=withdrawn' ) && false !== strpos( $loc, "nvms_p=$open" ), 'redirect with notice' );
	assert( array( $other ) === nvms_ids( get_post_meta( $open, 'dobrovolnici', true ) ), 'removed, other volunteer kept' );
	assert( null === $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $t WHERE user_id=%d AND ponuka_id=%d", $vol, $open ) ), 'pending feedback dropped' );
	assert( count( $mails ) === $n + 1, 'one mail' );
	$m = end( $mails );
	assert( 'k@example.com' === $m['to'] && false !== strpos( $m['subject'], 'Acc Open' ) && false !== strpos( $m['message'], 'Mária Nová' ), 'coordinator mail' );
	assert( false !== strpos( implode( "\n", (array) $m['headers'] ), 'Reply-To: Mária Nová <nvms-acc-v@example.com>' ), 'reply-to volunteer' );

	$loc = $post( array( 'nvms_account' => 'withdraw', 'ponuka_id' => (string) $closed, '_wpnonce' => wp_create_nonce( 'nvms_withdraw' ) ) );
	assert( false !== strpos( $loc, 'withdraw_invalid' ) && in_array( $vol, nvms_ids( get_post_meta( $closed, 'dobrovolnici', true ) ), true ), 'past ponuka refused' );
	$loc = $post( array( 'nvms_account' => 'withdraw', 'ponuka_id' => (string) $nodate, '_wpnonce' => 'bad' ) );
	assert( false !== strpos( $loc, 'nvms_msg=expired' ) && in_array( $vol, nvms_ids( get_post_meta( $nodate, 'dobrovolnici', true ) ), true ), 'bad nonce: no change' );
	wp_set_current_user( $coord );
	assert( '' === $post( array( 'nvms_account' => 'withdraw', 'ponuka_id' => (string) $nodate, '_wpnonce' => wp_create_nonce( 'nvms_withdraw' ) ) ), 'non-volunteer ignored' );
	wp_set_current_user( $vol );
	ok( 'withdraw: removed, feedback email cancelled, coordinator notified; past / bad nonce / non-volunteer refused' );
```

- [ ] **Step 2: Run** `T account.php` → fatal `undefined function nvms_account_handle_post()`.

- [ ] **Step 3: Implement** — create `includes/account-actions.php`:

```php
<?php
/**
 * Volunteer account: POST actions (withdraw, profile, delete). Router on init; PRG redirects with ?nvms_msg.
 */

defined( 'ABSPATH' ) || exit;

add_action( 'init', 'nvms_account_handle_post', 20 ); // after ACF (oblasti choices) and current user are ready

function nvms_account_redirect( $url ) {
	wp_safe_redirect( $url );
	exit;
}

function nvms_account_handle_post() {
	if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || empty( $_POST['nvms_account'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
		return;
	}
	// phpcs:disable WordPress.Security.NonceVerification -- verified below per action.
	$action = sanitize_key( wp_unslash( $_POST['nvms_account'] ) );
	$user   = wp_get_current_user();
	if ( ! in_array( $action, array( 'withdraw', 'profile', 'delete' ), true ) || ! $user->exists() || ! nvms_is_volunteer( $user ) ) {
		return;
	}
	$back = nvms_account_url( 'withdraw' === $action ? 'ponuky' : 'profil' );
	if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ?? '' ) ), 'nvms_' . $action ) ) {
		nvms_account_redirect( add_query_arg( 'nvms_msg', 'expired', $back ) );
		return;
	}
	if ( 'withdraw' === $action ) {
		$id = absint( $_POST['ponuka_id'] ?? 0 );
		nvms_account_redirect( add_query_arg( array( 'nvms_msg' => nvms_withdraw( $user->ID, $id ), 'nvms_p' => $id ), $back ) );
	}
	// phpcs:enable
}

function nvms_withdraw( $user_id, $ponuka_id ) {
	if ( 'ponuka' !== get_post_type( $ponuka_id ) || ! nvms_ponuka_is_current( $ponuka_id ) || ! nvms_remove_volunteer( $ponuka_id, $user_id ) ) {
		return 'withdraw_invalid';
	}
	nvms_notify_withdraw( $user_id, $ponuka_id );
	return 'withdrawn';
}

/** Plain-text mail to the ponuka coordinator. Failure is logged; the withdrawal stands. */
function nvms_notify_withdraw( $user_id, $ponuka_id ) {
	$to = sanitize_email( (string) get_post_meta( $ponuka_id, 'coordinator_email', true ) );
	$u  = get_userdata( $user_id );
	if ( ! $to || ! $u ) {
		return;
	}
	$name  = trim( $u->first_name . ' ' . $u->last_name );
	$name  = $name ? $name : $u->display_name;
	$title = get_the_title( $ponuka_id );
	$phone = (string) get_user_meta( $user_id, 'telephone', true );
	$body  = "Dobrý deň,\n\n"
		. sprintf( "dobrovoľník/čka %s sa odhlásil/a z ponuky „%s“.\n\n", $name, $title )
		. sprintf( "E-mail: %s\nTelefón: %s\n\n", $u->user_email, $phone ? $phone : '—' )
		. 'Táto správa bola odoslaná automaticky zo stránky ' . home_url( '/' );
	$headers = array( sprintf( 'Reply-To: %s <%s>', str_replace( array( "\r", "\n", '<', '>', ',' ), '', $name ), $u->user_email ) );
	if ( ! wp_mail( $to, 'Dobrovoľník sa odhlásil z ponuky ' . $title, $body, $headers ) ) {
		error_log( "nvms: withdraw mail failed (ponuka $ponuka_id, user $user_id)" ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
	}
}
```

In `neziskovky-dobrovolnici.php` after `require_once NVMS_DIR . 'includes/account.php';` add `require_once NVMS_DIR . 'includes/account-actions.php';`.

- [ ] **Step 4: Run** `T account.php` → 5 ✓ + `ALL OK`; `T run.php` → `ALL OK`.

- [ ] **Step 5: Commit**

```bash
git add includes/account-actions.php neziskovky-dobrovolnici.php tests/integration/account.php
git commit -m "Account: withdraw from a ponuka (cancels feedback email, notifies coordinator)"
```

---

### Task 5: Profile save

**Files:**
- Modify: `includes/account-actions.php`
- Test: `tests/integration/account.php`

**Interfaces:**
- Consumes: `NVMS_GENDERS`, `NVMS_OKRESY`, `NVMS_NEWSLETTER_LABEL`, `nvms_oblasti_choices()`, router from Task 4.
- Produces:
  - `nvms_profile_clean( array $raw ): array` (keys: first_name, last_name, user_email, telephone, volunteer_gender, oblasti, okres, newsletter)
  - `nvms_save_profile( int $user_id, array $raw ): array` (field → error message; empty = saved)
  - `nvms_profile_state( ?array $set = null ): array{errors: array, input: array}` (read by `nvms_render_profile_tab`)

- [ ] **Step 1: Write the failing test** — insert before `echo "ALL OK\n";`:

```php
	// Profile.
	$profile = array(
		'nvms_account'     => 'profile',
		'_wpnonce'         => wp_create_nonce( 'nvms_profile' ),
		'first_name'       => '',
		'last_name'        => 'Nová',
		'user_email'       => 'nvms-acc-o@example.com', // taken by $other
		'telephone'        => '0905 123 456',
		'volunteer_gender' => 'žena',
		'oblasti'          => array( 'Seniori', '<b>Hack</b>' ),
		'okres'            => 'Senec',
		'newsletter'       => '1',
	);
	assert( '' === $post( $profile ), 'invalid: no redirect' );
	$state = nvms_profile_state();
	assert( isset( $state['errors']['first_name'], $state['errors']['user_email'] ) && 'Nová' === $state['input']['last_name'], 'errors + kept input' );
	assert( 'nvms-acc-v@example.com' === get_userdata( $vol )->user_email, 'nothing saved' );
	$_GET = array( 'tab' => 'profil' );
	assert( false !== strpos( nvms_render_account(), 'Tento e-mail už používa iný účet' ), 'error rendered' );
	nvms_profile_state( array( 'errors' => array(), 'input' => array() ) );

	$profile['first_name'] = 'Mária';
	$profile['user_email'] = 'nvms-acc-v2@example.com';
	$loc                   = $post( $profile );
	clean_user_cache( $vol );
	$u = get_userdata( $vol );
	assert( false !== strpos( $loc, 'nvms_msg=saved' ) && 'nvms-acc-v2@example.com' === $u->user_email, 'saved email' );
	assert( array( 'Seniori' ) === get_user_meta( $vol, 'nvms_oblasti', true ) && 'Senec' === get_user_meta( $vol, 'nvms_okres', true ), 'oblasti filtered, okres' );
	assert( array( NVMS_NEWSLETTER_LABEL ) === get_user_meta( $vol, 'newsletter', true ) && 'žena' === get_user_meta( $vol, 'volunteer_gender', true ), 'UM formats' );
	assert( 100 === nvms_profile_completeness( $vol ), 'complete' );
	unset( $profile['newsletter'] );
	$post( $profile );
	assert( array() === get_user_meta( $vol, 'newsletter', true ), 'newsletter off' );
	$_GET = array();
	ok( 'profile: validation keeps input, duplicate email refused, saves UM-compatible meta, oblasti limited to choices' );
```

- [ ] **Step 2: Run** `T account.php` → Expected: fatal `Call to undefined function nvms_profile_state()`.

- [ ] **Step 3: Implement** — in `includes/account-actions.php`, inside `nvms_account_handle_post()` replace the `if ( 'withdraw' === $action ) { … }` block with:

```php
	if ( 'withdraw' === $action ) {
		$id = absint( $_POST['ponuka_id'] ?? 0 );
		nvms_account_redirect( add_query_arg( array( 'nvms_msg' => nvms_withdraw( $user->ID, $id ), 'nvms_p' => $id ), $back ) );
	} elseif ( 'profile' === $action ) {
		if ( ! nvms_save_profile( $user->ID, wp_unslash( $_POST ) ) ) {
			nvms_account_redirect( add_query_arg( 'nvms_msg', 'saved', $back ) );
		} // else: errors kept in nvms_profile_state(), page renders the form again
	}
```

and append to the file:

```php
/** Request-scoped form state for re-rendering after validation errors. */
function nvms_profile_state( $set = null ) {
	static $state = array( 'errors' => array(), 'input' => array() );
	if ( null !== $set ) {
		$state = $set;
	}
	return $state;
}

function nvms_profile_clean( array $raw ) {
	$gender = (string) ( $raw['volunteer_gender'] ?? '' );
	$okres  = (string) ( $raw['okres'] ?? '' );
	return array(
		'first_name'       => sanitize_text_field( (string) ( $raw['first_name'] ?? '' ) ),
		'last_name'        => sanitize_text_field( (string) ( $raw['last_name'] ?? '' ) ),
		'user_email'       => sanitize_email( (string) ( $raw['user_email'] ?? '' ) ),
		'telephone'        => sanitize_text_field( (string) ( $raw['telephone'] ?? '' ) ),
		'volunteer_gender' => in_array( $gender, NVMS_GENDERS, true ) ? $gender : '',
		'oblasti'          => array_values( array_intersect( nvms_oblasti_choices(), array_map( 'strval', (array) ( $raw['oblasti'] ?? array() ) ) ) ),
		'okres'            => in_array( $okres, NVMS_OKRESY, true ) ? $okres : '',
		'newsletter'       => ! empty( $raw['newsletter'] ),
	);
}

/** @return array Field => error message. Empty = saved. */
function nvms_save_profile( $user_id, array $raw ) {
	$v = nvms_profile_clean( $raw );
	$e = array();
	foreach ( array( 'first_name' => 'Vyplňte meno.', 'last_name' => 'Vyplňte priezvisko.', 'telephone' => 'Vyplňte telefón.' ) as $key => $message ) {
		if ( '' === $v[ $key ] ) {
			$e[ $key ] = $message;
		}
	}
	$owner = $v['user_email'] ? email_exists( $v['user_email'] ) : false;
	if ( ! is_email( $v['user_email'] ) ) {
		$e['user_email'] = 'Zadajte platný e-mail.';
	} elseif ( $owner && (int) $owner !== (int) $user_id ) {
		$e['user_email'] = 'Tento e-mail už používa iný účet.';
	}
	if ( ! $e ) {
		$r = wp_update_user( array( 'ID' => $user_id, 'first_name' => $v['first_name'], 'last_name' => $v['last_name'], 'user_email' => $v['user_email'] ) ); // WP notifies the old address on email change
		if ( is_wp_error( $r ) ) {
			$e['user_email'] = $r->get_error_message();
		}
	}
	if ( $e ) {
		nvms_profile_state( array( 'errors' => $e, 'input' => $v ) );
		return $e;
	}
	update_user_meta( $user_id, 'telephone', $v['telephone'] );
	update_user_meta( $user_id, 'volunteer_gender', $v['volunteer_gender'] );
	update_user_meta( $user_id, 'nvms_oblasti', $v['oblasti'] );
	update_user_meta( $user_id, 'nvms_okres', $v['okres'] );
	update_user_meta( $user_id, 'newsletter', $v['newsletter'] ? array( NVMS_NEWSLETTER_LABEL ) : array() ); // UM checkbox format
	if ( function_exists( 'UM' ) && method_exists( UM()->user(), 'remove_cache' ) ) {
		UM()->user()->remove_cache( $user_id );
	}
	return array();
}
```

- [ ] **Step 4: Run** `T account.php` → 6 ✓ + `ALL OK`.

- [ ] **Step 5: Commit**

```bash
git add includes/account-actions.php tests/integration/account.php
git commit -m "Account: profile edit (registration fields, oblasti, okres, newsletter)"
```

---

### Task 6: Delete account

**Files:**
- Modify: `includes/account-actions.php`
- Test: `tests/integration/account.php`

**Interfaces:**
- Consumes: `nvms_user_ponuky`, `nvms_remove_volunteer`, router.
- Produces: `nvms_delete_account( int $user_id, string $typed_email ): bool`.

- [ ] **Step 1: Write the failing test** — insert before `echo "ALL OK\n";` (must be the **last** block: it deletes `$vol`):

```php
	// Delete account (last: removes $vol).
	$loc = $post( array( 'nvms_account' => 'delete', '_wpnonce' => wp_create_nonce( 'nvms_delete' ), 'confirm_email' => 'wrong@example.com' ) );
	assert( false !== strpos( $loc, 'delete_invalid' ) && get_userdata( $vol ), 'wrong email refused' );
	$loc = $post( array( 'nvms_account' => 'delete', '_wpnonce' => wp_create_nonce( 'nvms_delete' ), 'confirm_email' => 'NVMS-ACC-V2@example.com' ) );
	clean_user_cache( $vol );
	assert( false !== strpos( $loc, 'nvms_msg=deleted' ) && ! get_userdata( $vol ), 'user deleted' );
	assert( ! in_array( $vol, nvms_ids( get_post_meta( $nodate, 'dobrovolnici', true ) ), true ) && ! in_array( $vol, nvms_ids( get_post_meta( $closed, 'dobrovolnici', true ) ), true ), 'removed from ponuky' );
	assert( null === $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $t WHERE user_id=%d AND sent_at IS NULL", $vol ) ), 'unsent feedback dropped' );
	assert( '1' === $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $t WHERE user_id=%d AND ponuka_id=%d", $vol, $closed ) ), 'answered feedback kept for stats' );
	assert( 0 === get_current_user_id(), 'logged out' );
	ok( 'delete account: email confirmation, removed from ponuky, answered feedback kept, logged out' );
```

- [ ] **Step 2: Run** `T account.php` → AssertionError `wrong email refused` (router ignores `delete`, no redirect).

- [ ] **Step 3: Implement** — in `nvms_account_handle_post()` extend the chain after the `profile` branch:

```php
	} elseif ( nvms_delete_account( $user->ID, (string) wp_unslash( $_POST['confirm_email'] ?? '' ) ) ) {
		nvms_account_redirect( add_query_arg( 'nvms_msg', 'deleted', nvms_account_url() ) );
	} else {
		nvms_account_redirect( add_query_arg( 'nvms_msg', 'delete_invalid', $back ) );
	}
```

(The final `else` is only reached for `delete`: `withdraw` and `profile` are handled above.)

Append to the file:

```php
/**
 * GDPR self-delete. Sent/answered feedback rows stay (statistics) with the orphaned user ID —
 * UNIQUE(user_id, ponuka_id) rules out zeroing it; after deletion the ID identifies no one.
 */
function nvms_delete_account( $user_id, $typed_email ) {
	$user = get_userdata( $user_id );
	if ( ! $user || ! nvms_is_volunteer( $user ) || 0 !== strcasecmp( trim( $typed_email ), $user->user_email ) ) {
		return false;
	}
	$list = nvms_user_ponuky( $user_id );
	foreach ( array_merge( $list['current'], $list['past'] ) as $ponuka ) {
		nvms_remove_volunteer( $ponuka->ID, $user_id );
	}
	wp_logout();
	require_once ABSPATH . 'wp-admin/includes/user.php';
	if ( is_multisite() ) {
		require_once ABSPATH . 'wp-admin/includes/ms.php';
		if ( count( get_blogs_of_user( $user_id ) ) > 1 ) { // also a member elsewhere in the network: leave this site only
			remove_user_from_blog( $user_id, get_current_blog_id() );
			return true;
		}
		return wpmu_delete_user( $user_id );
	}
	return wp_delete_user( $user_id );
}
```

- [ ] **Step 4: Run** `T account.php` → 7 ✓ + `ALL OK`; `T run.php` → `ALL OK`.

- [ ] **Step 5: Commit**

```bash
git add includes/account-actions.php tests/integration/account.php
git commit -m "Account: delete own account (email confirmation, multisite-aware)"
```

---

### Task 7: Login redirect, menu label, settings, uninstall

**Files:**
- Modify: `includes/account.php` (filters)
- Modify: `includes/admin.php` (settings)
- Modify: `uninstall.php`
- Test: `tests/integration/account.php`

**Interfaces:**
- Consumes: `nvms_account_enabled()`, `nvms_account_url()`, `nvms_is_volunteer()`.
- Produces: filters on `um_login_redirect_url` and `wp_nav_menu_objects`; options `nvms_account_enabled` (0/1), `nvms_account_page_id`.

- [ ] **Step 1: Write the failing test** — insert **before the "Delete account" block** (it needs `$vol`):

```php
	// Switch: login redirect + menu label.
	$item = (object) array( 'title' => 'Prihlásenie', 'url' => home_url( '/prihlasenie/' ) );
	update_option( 'nvms_account_enabled', 0 );
	assert( '/' === apply_filters( 'um_login_redirect_url', '/', $vol ), 'off: redirect unchanged' );
	assert( 'Prihlásenie' === apply_filters( 'wp_nav_menu_objects', array( clone $item ), new stdClass() )[0]->title, 'off: menu unchanged' );
	update_option( 'nvms_account_enabled', 1 );
	assert( nvms_account_url() === apply_filters( 'um_login_redirect_url', '/', $vol ), 'on: volunteer → account' );
	assert( '/' === apply_filters( 'um_login_redirect_url', '/', $coord ), 'on: coordinator unchanged' );
	$menu = apply_filters( 'wp_nav_menu_objects', array( clone $item ), new stdClass() );
	assert( 'Môj účet' === $menu[0]->title && nvms_account_url() === $menu[0]->url, 'on: menu label for volunteer' );
	ok( 'switch: login redirect + menu label only when on, only for volunteers' );
```

- [ ] **Step 2: Run** `T account.php` → AssertionError `on: volunteer → account`.

- [ ] **Step 3: Implement** — append to `includes/account.php`:

```php
/* ---------- Behind the switch ---------- */

add_filter(
	'um_login_redirect_url',
	function ( $url, $user_id ) {
		return nvms_account_enabled() && nvms_is_volunteer( get_userdata( $user_id ) ) && nvms_account_url() ? nvms_account_url() : $url;
	},
	10,
	2
);

/** Logged-in volunteers: the "Prihlásenie" menu item becomes "Môj účet". */
add_filter(
	'wp_nav_menu_objects',
	function ( $items ) {
		if ( ! nvms_account_enabled() || ! nvms_is_volunteer() || ! nvms_account_url() ) {
			return $items;
		}
		foreach ( $items as $item ) {
			if ( false !== strpos( (string) $item->url, '/prihlasenie' ) ) {
				$item->title = 'Môj účet';
				$item->url   = nvms_account_url();
			}
		}
		return $items;
	}
);
```

In `includes/admin.php` → `nvms_register_settings()`, after `register_setting( 'nvms', 'nvms_offers_url', … );` add:

```php
	register_setting( 'nvms', 'nvms_account_enabled', array( 'sanitize_callback' => 'absint' ) );
	register_setting( 'nvms', 'nvms_account_page_id', array( 'sanitize_callback' => 'absint' ) );
```

and after the `add_settings_field( 'nvms_offers_url', … );` call add:

```php
	add_settings_field(
		'nvms_account_enabled',
		'Môj účet pre dobrovoľníkov',
		function () {
			printf( '<label><input type="checkbox" name="nvms_account_enabled" value="1"%s> Zapnúť Môj účet</label>', checked( (bool) get_option( 'nvms_account_enabled' ), true, false ) );
			echo '<p class="description">Po prihlásení dobrovoľník príde na stránku účtu a položka menu „Prihlásenie“ sa zmení na „Môj účet“. Vypnuté = stránka funguje len cez priamy odkaz (na ukážku).</p>';
			wp_dropdown_pages(
				array(
					'name'             => 'nvms_account_page_id',
					'selected'         => (int) get_option( 'nvms_account_page_id' ),
					'show_option_none' => '—',
				)
			);
			if ( nvms_account_url() ) {
				printf( ' <a href="%s" target="_blank">Zobraziť</a>', esc_url( nvms_account_url() ) );
			}
		},
		'nvms-settings',
		'nvms_main'
	);
```

In `uninstall.php` add `'nvms_account_enabled', 'nvms_account_page_id'` to the option list (after `'nvms_offers_url'`).

- [ ] **Step 4: Run** `T account.php` → 8 ✓ + `ALL OK`; `T run.php` → `ALL OK`; lint all changed PHP files with `"$PHP" -l`.

- [ ] **Step 5: Commit**

```bash
git add includes/account.php includes/admin.php uninstall.php tests/integration/account.php
git commit -m "Account: login redirect + menu label behind 'Zapnúť Môj účet' switch; settings"
```

---

### Task 8: Browser check (local), README, PR

**Files:**
- Modify: `README.md` (new section)
- Scratch (not committed): `/private/tmp/claude-501/s/937532831512/scratchpad/e2e/account.js`

- [ ] **Step 1: Seed + enable locally**

```bash
SP=/private/tmp/claude-501/s/937532831512/scratchpad; cd "$SP/e2e"
WPROOT="/Users/martinstarosta/Local Sites/dobrovolnictvoba/app/public"
W(){ (cd "$WPROOT" && "$PHP" -d memory_limit=1G -d error_reporting=0 -d mysqli.default_socket="$SOCK" /Applications/Local.app/Contents/Resources/extraResources/bin/wp-cli/posix/wp --skip-plugins=wordfence "$@"); }
W eval-file wp-content/plugins/neziskovky-dobrovolnici/tests/e2e/seed.php > seed.json
VOL=$(python3 -c "import json;print(json.load(open('seed.json'))['users']['e2e-volunteer']['id'])")
PID=$(python3 -c "import json;print(json.load(open('seed.json'))['ponuka_id'])")
W eval "wp_update_post(array('ID'=>$PID,'post_status'=>'publish')); update_post_meta($PID,'dobrovolnici',array('$VOL')); update_post_meta($PID,'coordinator_email','koord@example.com'); update_post_meta($PID,'do','$(date -v+20d +%Y%m%d)');"
W option update nvms_account_enabled 1
(cd "$WPROOT" && "$PHP" -d memory_limit=1G -d error_reporting=0 -d mysqli.default_socket="$SOCK" $SP/cookies.php $VOL) > cookies.json
```

- [ ] **Step 2: Browser script** — create `$SP/e2e/account.js`:

```js
const {chromium}=require('../node_modules/playwright'); const C=require('./cookies.json'); const S=require('./seed.json');
const URL='http://localhost:10031', VOL=String(S.users['e2e-volunteer'].id);
const hide=()=>document.addEventListener('DOMContentLoaded',()=>{const s=document.createElement('style');s.textContent='#cmplz-cookiebanner-container{display:none!important}';document.head.appendChild(s);});
(async()=>{const b=await chromium.launch(); try{
  for (const [name,vp] of [['desktop',{width:1280,height:900}],['mobile',{width:390,height:844}]]) {
    const c=await b.newContext({viewport:vp}); await c.addCookies(C[VOL]); const p=await c.newPage(); await p.addInitScript(hide);
    await p.goto(URL+'/moj-ucet/'); await p.screenshot({path:`shots/acc-${name}-ponuky.png`,fullPage:true});
    if (!(await p.getByText('E2E Test Ponuka').count())) throw new Error('signup not listed');
    await p.goto(URL+'/moj-ucet/?tab=profil'); await p.screenshot({path:`shots/acc-${name}-profil.png`,fullPage:true});
    if (name==='desktop') {
      await p.fill('#nvms-telephone','0905000111'); await p.selectOption('#nvms-okres','Senec'); await p.click('text=Uložiť');
      await p.getByText('Profil uložený').waitFor();
      await p.goto(URL+'/moj-ucet/'); p.once('dialog',d=>d.accept()); await p.click('text=Zrušiť prihlásenie');
      await p.getByText('Boli ste odhlásený/á').waitFor(); await p.screenshot({path:`shots/acc-desktop-withdrawn.png`,fullPage:true});
      await p.goto(URL+'/'); const menu=await p.getByRole('link',{name:'Môj účet'}).count(); console.log('menu "Môj účet" links:',menu);
    }
    await c.close();
  }
  const anon=await (await b.newContext()).newPage(); const r=await anon.goto(URL+'/moj-ucet/'); console.log('logged-out lands on', anon.url());
  console.log('E2E OK');
} finally { await b.close(); }})();
```

- [ ] **Step 3: Run** `cd "$SP/e2e" && mkdir -p shots && node account.js`
Expected: `E2E OK`, menu link count ≥ 1 (if 0: Oxygen menu doesn't use `wp_nav_menu` — report, don't hack), logged-out URL contains `/login/` with `redirect_to`. Open the 5 screenshots and check: sidebar card + bar, pills, coordinator line, mobile tab strip, profile form, withdraw notice. Mailpit (http://localhost:10027) may show the coordinator mail only if local From works; the integration test already covers content.

- [ ] **Step 4: Teardown** `W eval-file wp-content/plugins/neziskovky-dobrovolnici/tests/e2e/seed.php teardown; W option update nvms_account_enabled 0`

- [ ] **Step 5: README** — add after the "Ponuky, organizations, signup" section:

```markdown
## Môj účet (volunteer account)

Page `/moj-ucet/` (shortcode `[nvms_ucet]`, created automatically). Volunteers (`um_custom_role_1`) see:

- **Moje ponuky** — *Aktuálne* / *Minulé*. Current = event date (`konanie_od`/`konanie_do`) not passed, or published without event date. "Zrušiť prihlásenie" removes them from the ponuka, cancels the pending feedback email and emails the coordinator (`coordinator_email`). Past rows link to the feedback form ("Ohodnotiť") once the email was sent.
- **Môj profil** — name, email, phone, gender, oblasti (choices of the ponuka ACF field *Oblasti dobrovoľníctva*), okres, newsletter; account deletion (type own email).

Spätná väzba → Nastavenia → **Zapnúť Môj účet**: volunteers land on the page after login and the "Prihlásenie" menu item becomes "Môj účet". Off = page reachable only by direct link.
```

- [ ] **Step 6: Commit, push, PR** (ask Martin before pushing — outward-facing)

```bash
git add README.md && git commit -m "README: Môj účet"
git push -u origin feat/volunteer-account
gh pr create --title "Môj účet: volunteer account page" --body "…summary, test results, screenshots note, rollout: switch off by default…

🤖 Generated with [Claude Code](https://claude.com/claude-code)

https://claude.ai/code/session_01ARhWAH2cPsc85R7Yti2jJX"
gh pr checks --watch
```

Expected: lint + test jobs green. Merge = deploy v0.1.5 with the switch off; do not enable on prod until BDC preview and after the 2026 send (21.–24. 12.).
