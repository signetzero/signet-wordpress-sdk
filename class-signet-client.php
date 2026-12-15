<?php
/**
 * Signet license client SDK — drop this single file into a premium plugin.
 *
 * Copyright (c) 2026 Signet. MIT License: https://opensource.org/license/mit
 *
 *   require __DIR__ . '/class-signet-client.php';
 *   $signet = new Signet_Client([
 *       'product'     => 'my-plugin',                    // Signet product slug
 *       'server'      => 'https://api.example.com/t/your-account',
 *       'public_key'  => '<hex from Products > your product > Integration>',
 *       'plugin_file' => __FILE__,                       // enables update delivery
 *       'version'     => '1.0.0',
 *       'name'        => 'My Plugin',
 *   ]);
 *   if ($signet->has('pro')) { ... }
 *
 * Behavior contract: cached signed payload verified offline on
 * every use; background revalidation every 3–7 days with jitter; silent failure
 * on network errors — the site never breaks because the license server is down.
 *
 * When copying this file into a product:
 *
 *   1. Copy it VERBATIM — there is nothing in it to edit. The class name is
 *      set per product by the dashboard on download, and the text domain
 *      defaults to the product slug. A copy you edited is a copy that stops
 *      receiving fixes.
 *   2. `public_key` MUST be a constant compiled into the plugin. Never let it be
 *      overridden from wp-config.php: whoever supplies the key supplies the
 *      signatures it checks, which is a total bypass. Letting `server` be
 *      overridden is fine — the answer still has to verify against our key.
 *   3. Do not add a master key or an "unlocked" filter. The supported way to
 *      unlock a site without a license is a support token minted by Signet:
 *      signed, bound to one host, and dead after at most 30 days.
 */

defined('ABSPATH') || exit;
class Signet_Client {

	/**
	 * Bump on every change to this file, and never edit a copy without bumping.
	 *
	 * This file is copied into every product rather than shared, so the same fix
	 * has to be applied N times — three times this month alone, and each round
	 * left some copies behind. A constant makes "which copies are stale?" a grep
	 * instead of a diff.
	 */
	const SDK_VERSION = '1.3.19';

	private $cfg;
	private $option;
	private $hook;

	public function __construct( array $cfg ) {
		/*
		 * The text domain is the literal 'signet-sdk' at every call site, and the
		 * dashboard substitutes the product's own on download — the same
		 * mechanism that sets the class name.
		 *
		 * It was briefly a config value read at runtime, which looked like it
		 * resolved the trade-off and instead cancelled the translation work
		 * outright: extraction tools only see literals, so WP-CLI produced a POT
		 * containing none of these strings and reported success. Wrapped in
		 * __(), invisible to translators, worse than untranslated because it
		 * looks done.
		 */
		$this->cfg    = $cfg + array(
			'channel'       => 'stable',
			'settings_page' => true,
			'version'       => '',
			'name'          => $cfg['product'],
		);
		$this->option = 'signet_' . $cfg['product'];
		$this->hook   = 'signet_validate_' . $cfg['product'];

		add_action( $this->hook, array( $this, 'revalidate' ) );
		$state = $this->state();
		if ( ! empty( $state['key'] ) && ! wp_next_scheduled( $this->hook ) ) {
			$this->schedule();
		}
		if ( ! empty( $cfg['plugin_file'] ) ) {
			add_filter( 'pre_set_site_transient_update_plugins', array( $this, 'inject_update' ) );
			add_filter( 'plugins_api', array( $this, 'plugin_info' ), 10, 3 );
			// Last, not at 10: a plugin whose filter returns false whatever it is
			// given would otherwise discard our download, and core then fetches the
			// package without the key and fails with "Not Found" (a customer site, 2026-11).
			add_filter( 'upgrader_pre_download', array( $this, 'download_package' ), PHP_INT_MAX - 100, 3 );
		}
		if ( $this->cfg['settings_page'] && is_admin() ) {
			add_action( 'admin_menu', array( $this, 'register_settings_page' ) );
		}
	}

	/* ---- canonical JSON + signature (the token format) ------------------ */

	public static function stable_json( $v ) {
		/*
		 * json_encode, deliberately — not wp_json_encode.
		 *
		 * These bytes are what the Ed25519 signature is computed over, and both
		 * ends of the contract have to produce them identically. wp_json_encode
		 * imposes its own depth limit and pre-sanitises for UTF-8, either of
		 * which can change the output and make every signature fail to verify.
		 */
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Canonical bytes for signature verification.
		return json_encode( self::sort_keys( $v ), JSON_UNESCAPED_SLASHES );
	}

	private static function sort_keys( $v ) {
		if ( ! is_array( $v ) ) {
			return $v;
		}
		$is_list = function_exists( 'array_is_list' ) ? array_is_list( $v ) : $v === array_values( $v );
		$out     = array_map( array( __CLASS__, 'sort_keys' ), $v );
		if ( ! $is_list ) {
			ksort( $out, SORT_STRING );
		}
		return $out;
	}

	public static function verify_signed( $lic, $public_key_hex ) {
		if ( empty( $lic['payload'] ) || empty( $lic['sig'] ) ) {
			return false;
		}
		if ( ! function_exists( 'sodium_crypto_sign_verify_detached' ) ) {
			return false; // WordPress core polyfills sodium, so this never happens in WP
		}
		/*
		 * hex2bin() emits a warning and returns false for anything that is not
		 * even-length hexadecimal, and that false reaches sodium as a TypeError.
		 * TypeError is an Error, not an Exception, so the catch below never saw
		 * it: a licence row mangled by a half-finished migration — or edited by
		 * hand by someone probing the licensing — took the whole site down
		 * instead of simply reading as unlicensed.
		 */
		if ( ! self::is_hex( $lic['sig'] ) || ! self::is_hex( $public_key_hex ) ) {
			return false;
		}
		try {
			return sodium_crypto_sign_verify_detached(
				hex2bin( $lic['sig'] ),
				self::stable_json( $lic['payload'] ),
				hex2bin( $public_key_hex )
			);
		} catch ( Throwable $e ) {
			return false;
		}
	}

	/** Even-length hexadecimal, and nothing else — hex2bin() warns on the rest. */
	private static function is_hex( $value ) {
		return is_string( $value )
			&& '' !== $value
			&& 0 === strlen( $value ) % 2
			&& ctype_xdigit( $value );
	}

	/* ---- license state ---------------------------------------------------- */

	/**
	 * This site's licence identity: the host of the home address saved in
	 * Settings > General, the same on every request.
	 *
	 * Not home_url(). WPML and Polylang, when each language has its own domain,
	 * filter home_url() to the domain of the language being served. Until
	 * 1.3.16 a translated domain therefore named a site the licence was never
	 * activated for: the gate stayed closed there, and a background check that
	 * happened to run on that domain heard "Instance not activated" and removed
	 * the licence for the whole site. On a site without such a filter the saved
	 * address has the host home_url() gave, so existing activations keep theirs.
	 */
	private function instance() {
		return self::host( get_option( 'home' ) );
	}

	/** Whether a licence bound to this host belongs to this site. */
	private function is_here( $instance ) {
		// The served host too: a site whose filter changed the host when it was
		// activated (before 1.3.16) holds its seat under that host.
		return $instance === $this->instance() || $instance === self::host( home_url() );
	}

	/** The host the server holds this site's seat under, for every call that names the site. */
	private function seat() {
		$p = $this->license();
		return $p ? $p['instance'] : $this->instance();
	}

	private static function host( $url ) {
		/*
		 * Left as parse_url on purpose: the result is the identity the server has
		 * on file for every activated site, and both inputs are absolute URLs, so
		 * the inconsistency wp_parse_url() exists to smooth cannot arise here.
		 */
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Identity string; must not change.
		$host = strtolower( (string) parse_url( (string) $url, PHP_URL_HOST ) );
		return preg_replace( '/^www\./', '', $host );
	}

	/**
	 * Cached result of the last verification, and the payload it was for.
	 *
	 * @var array{key:string,payload:array|null}|null
	 */
	private $verified = null;

	/**
	 * The network search's answer for this request (see update_identity()).
	 *
	 * @var array<int,array|null> By blog id.
	 */
	private $identity = array();

	/**
	 * Update answers already fetched in this request, by transient key. A forced
	 * "Check again" saves the update transient twice, and each save asked the
	 * server again.
	 *
	 * @var array<string,mixed>
	 */
	private $fresh = array();

	/**
	 * The stored state: an array whose key is a string, or array().
	 *
	 * The SDK only ever writes that shape, but a bad import or a hand edit can
	 * leave a serialized object or a non-string key in the row, and PHP 8 throws
	 * a TypeError on either. A damaged row reads as "no licence".
	 *
	 * @return array
	 */
	private function state() {
		$s = get_option( $this->option, array() );
		return is_array( $s ) && isset( $s['key'] ) && is_string( $s['key'] ) ? $s : array();
	}

	/** Verified payload array, or null. Pure local check — no network, ever. */
	public function license() {
		$state = $this->state();
		$lic   = isset( $state['license'] ) && is_array( $state['license'] ) ? $state['license'] : null;

		if ( ! $lic ) {
			return null;
		}

		/*
		 * Verifying the Ed25519 signature costs tens of milliseconds, and this
		 * is asked several times per request — by the gate, by entitlement
		 * checks, and by the update filter. The answer is memoised against the
		 * stored payload itself, so a licence that is activated or cleared
		 * mid-request is still re-verified rather than served a stale yes.
		 */
		$key = md5( (string) wp_json_encode( $lic ) );

		if ( null !== $this->verified && $this->verified['key'] === $key ) {
			return $this->verified['payload'];
		}

		$payload = null;

		/*
		 * Without ext-sodium, WordPress verifies through sodium_compat, which
		 * costs 40 to 80 ms on every page load. A row that already passed the
		 * full check carries a keyed checksum of itself, and a matching
		 * checksum stands in for the signature. Anything else (a new row, a
		 * renewal, changed salts, a hand edit) is verified in full once and,
		 * if genuine and ours, gets a fresh checksum.
		 *
		 * The checksum lives in its own option, never in the licence row: a
		 * read that rewrote the row could overwrite an activation, a re-check
		 * or a deactivation that landed during its signature check (1.3.17 and
		 * 1.3.18 did). A stale checksum only costs one more full check.
		 */
		$mac   = $this->license_mac( $lic );
		$saved = get_option( $this->option . '_mac', '' );
		$known = '' !== $mac && is_string( $saved ) && hash_equals( $mac, $saved );

		if ( $known || self::verify_signed( $lic, $this->cfg['public_key'] ) ) {
			$p = $lic['payload'];

			if ( $p['product'] === $this->cfg['product'] && $this->is_here( $p['instance'] ) ) {
				$payload = $p;
				if ( ! $known ) {
					$this->remember( $mac );
				}
			}
		}

		$this->verified = array(
			'key'     => $key,
			'payload' => $payload,
		);

		return $payload;
	}

	/** Saves the checksum of a licence row that passed the full check (no-op without salts). */
	private function remember( $mac ) {
		if ( '' !== $mac ) {
			update_option( $this->option . '_mac', $mac, true );  // small, read on every page: autoloaded
		}
	}

	/**
	 * HMAC of the stored licence row and the public key, or '' when this site
	 * has no secret to key it with (then every request verifies in full).
	 *
	 * The constants are read directly, never through wp_salt(): when they are
	 * missing or placeholders, wp_salt() falls back to a random salt saved in
	 * the options table, and anyone able to edit the licence row could read
	 * that salt and forge the checksum. wp-config.php is out of their reach.
	 *
	 * @param array $lic Stored licence row.
	 * @return string
	 */
	private function license_mac( $lic ) {
		foreach ( array( 'AUTH_KEY', 'SECURE_AUTH_SALT' ) as $name ) {
			$v = defined( $name ) ? constant( $name ) : '';
			if ( ! is_string( $v ) || strlen( $v ) < 32 || false !== strpos( $v, 'put your unique phrase here' ) ) {
				return '';
			}
		}
		$json = wp_json_encode( $lic );
		if ( ! is_string( $json ) ) {
			return '';
		}
		return hash_hmac( 'sha256', 'signet-license|' . $this->cfg['public_key'] . '|' . $json, AUTH_KEY . SECURE_AUTH_SALT );
	}

	public function is_active() {
		$p = $this->license();
		if ( ! $p ) {
			return false;
		}
		if ( empty( $p['expires_at'] ) ) {
			return true; // lifetime
		}
		return time() <= $p['expires_at'] + ( isset( $p['grace_days'] ) ? $p['grace_days'] : 0 ) * DAY_IN_SECONDS;
	}

	public function has( $entitlement ) {
		$p = $this->license();
		return $p && $this->is_active() && in_array( $entitlement, isset( $p['entitlements'] ) ? $p['entitlements'] : array(), true );
	}

	/* ---- server calls ----------------------------------------------------- */

	private function api( $path, $body ) {
		$r = wp_remote_post( $this->cfg['server'] . $path, array(
			'timeout' => 5,
			'headers' => array( 'Content-Type' => 'application/json' ),
			'body'    => wp_json_encode( $body ),
		) );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		return array(
			'code' => wp_remote_retrieve_response_code( $r ),
			'json' => json_decode( wp_remote_retrieve_body( $r ), true ),
		);
	}

	/**
	 * Build a request body.
	 *
	 * `email` is sent whenever we have one. The Signet API accepts and ignores
	 * unknown fields today, so this is forward-compatible with server-side
	 * email verification without needing a client release to turn it on.
	 *
	 * @param string $key   License key.
	 * @param string $email Purchase email, if known.
	 * @return array
	 */
	private function req_body( $key, $email = '' ) {
		$body = array(
			'license_key' => $key,
			'product'     => $this->cfg['product'],
			'instance'    => array( 'type' => 'domain', 'id' => $this->seat(), 'label' => get_bloginfo( 'name' ) ),
		);

		if ( '' !== $email ) {
			$body['email'] = $email;
		}

		return $body;
	}

	/**
	 * Activate a license key on this site.
	 *
	 * @param string $key   License key.
	 * @param string $email Purchase email address.
	 * @return true|WP_Error
	 */
	public function activate( $key, $email = '' ) {
		$key = strtoupper( trim( $key ) );
		$r   = $this->api( '/v1/activate', $this->req_body( $key, $email ) );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		if ( 200 !== $r['code'] ) {
			// A 422's detail is a list, and callers may type the message as a string.
			$msg = isset( $r['json']['detail'] ) && is_string( $r['json']['detail'] ) ? $r['json']['detail'] : 'Activation failed';
			return new WP_Error( 'signet_activate', $msg );
		}
		// A 200 is not proof of a licence. A captive portal or a proxy can return
		// an HTML page with status 200, and reading ['license'] off that warns on
		// PHP 8 and then stores null — an "activated" site holding nothing, which
		// only shows up later as a licence that cannot be verified.
		if ( ! isset( $r['json']['license'] ) || ! is_array( $r['json']['license'] ) ) {
			return new WP_Error( 'signet_activate', 'The license server returned an unexpected response.' );
		}
		/*
		 * Shape is not identity. The check above asks "is this shaped like a
		 * licence" when this class can already answer "is this our licence" —
		 * and storing one we cannot verify makes activate() report success on a
		 * site that stays locked, because every read re-verifies and returns
		 * null. The customer is told it worked, it did not, and nothing on
		 * screen explains why.
		 */
		if ( ! self::verify_signed( $r['json']['license'], $this->cfg['public_key'] ) ) {
			return new WP_Error(
				'signet_activate',
				'The license server returned a licence this site could not verify.'
			);
		}
		/*
		 * Signature proves who issued it; binding proves who it is for. Both, or
		 * activation can still report success on a site that stays locked —
		 * license() refuses a payload bound elsewhere, so the gate never opens
		 * and nothing on screen says why.
		 *
		 * A stranger cannot reach this line: the signature check above already
		 * stopped them. What this catches is OUR mistake — a server-side seat or
		 * instance bug that returns a correctly signed licence for the wrong
		 * site or product. Deliberately a distinct message, because the two
		 * failures need different people to act.
		 *
		 * Suggested by a plugin maintainer after 1.3.1 dropped the equivalent
		 * check from a local patch; the comparison mirrors license() exactly.
		 */
		$p = $r['json']['license']['payload'];
		if ( ! isset( $p['product'], $p['instance'] )
			|| $p['product'] !== $this->cfg['product']
			|| ! $this->is_here( $p['instance'] ) ) {
			return new WP_Error(
				'signet_activate',
				'The license returned does not match this product or this site.'
			);
		}
		update_option(
			$this->option,
			array(
				'key'     => $key,
				'email'   => $email,
				'license' => $r['json']['license'],
			),
			false
		);
		$this->remember( $this->license_mac( $r['json']['license'] ) );
		delete_site_transient( 'signet_upd_' . $this->cfg['product'] . '_' . $this->cfg['version'] );
		$this->forget();
		$this->schedule();
		return true;
	}

	public function deactivate() {
		$state = $this->state();
		if ( ! empty( $state['key'] ) ) {
			// Best-effort: a failed call must not block local deactivation.
			$this->api( '/v1/deactivate', $this->req_body( $state['key'], $this->stored_email() ) );
		}
		delete_option( $this->option );
		delete_option( $this->option . '_mac' );
		wp_clear_scheduled_hook( $this->hook );
		delete_site_transient( 'signet_upd_' . $this->cfg['product'] . '_' . $this->cfg['version'] );
		$this->forget();
	}

	/** Drops what this request remembered about the licence and update answers. */
	private function forget() {
		$this->identity = array();
		$this->fresh    = array();
	}

	/**
	 * The key and seat that update checks and downloads speak for.
	 *
	 * This site's own when it holds an active licence. On multisite, WordPress
	 * keeps one update list for the whole network and usually builds it as the
	 * main site, so a network whose main site is unlicensed was never offered
	 * updates, even with licensed subsites. There it falls back to a site in
	 * the network that holds an active licence for this product, preferring
	 * one that still gets updates, and asks with that site's key and seat.
	 * Archived, spam and deleted sites are skipped: nobody visits them, so
	 * their licence is never re-checked. Only update checks and downloads come
	 * here, never a page render.
	 *
	 * @return array{key:string,seat:string}|null
	 */
	private function update_identity() {
		$own = $this->own_identity();
		if ( ( $own && $own['updates'] ) || ! function_exists( 'is_multisite' ) || ! is_multisite() || ! function_exists( 'get_sites' ) ) {
			return $own;
		}
		$me = (int) get_current_blog_id();
		if ( array_key_exists( $me, $this->identity ) ) {
			return $this->identity[ $me ];  // the network search runs once per request and site
		}
		$best  = $own;
		$sites = get_sites( array(
			'fields'   => 'ids',
			'number'   => 100,  // ponytail: a larger network licenses its main site or one of the first 100
			'archived' => 0,
			'spam'     => 0,
			'deleted'  => 0,
		) );
		foreach ( $sites as $blog ) {
			if ( (int) $blog === $me ) {
				continue;
			}
			switch_to_blog( $blog );
			try {
				$found = $this->own_identity();
			} finally {
				restore_current_blog();  // never leave WordPress on another site, whatever threw
			}
			if ( $found && ( $found['updates'] || ! $best ) ) {
				$best = $found;
				if ( $found['updates'] ) {
					break;
				}
			}
		}
		$this->identity[ $me ] = $best;
		return $best;
	}

	/** This site's key and seat when it holds an active licence (and whether it still gets updates), else null. */
	private function own_identity() {
		if ( ! $this->is_active() ) {
			return null;
		}
		$p     = (array) $this->license();
		$state = $this->state();
		// Updates end at updates_until when the plan keeps the app running, else at expiry (grace keeps only the app).
		$until = isset( $p['updates_until'] ) ? (int) $p['updates_until'] : ( empty( $p['expires_at'] ) ? 0 : (int) $p['expires_at'] );
		return array(
			'key'     => isset( $state['key'] ) ? $state['key'] : '',
			'seat'    => $this->seat(),
			'updates' => 0 === $until || $until >= time(),
		);
	}

	/**
	 * Email stored alongside the license key, if any.
	 *
	 * @return string
	 */
	private function stored_email() {
		$state = $this->state();

		return isset( $state['email'] ) ? (string) $state['email'] : '';
	}

	/**
	 * Cron callback. Offline-first: network failure changes nothing.
	 *
	 * @return bool Whether the license server answered for certain: a licence
	 *              this site verified (stored), or revoked, refunded or gone
	 *              (removed). An unreachable server, a 429, a 200 that isn't
	 *              JSON or an "ok" this site can't verify return false, change
	 *              nothing, and retry in 6 hours. The cron path ignores this; a
	 *              Refresh button needs it so it can't report success on those.
	 *              Before 1.3.18 those last three returned true.
	 */
	public function revalidate() {
		$state = $this->state();
		if ( empty( $state['key'] ) ) {
			return false;
		}
		$r = $this->api( '/v1/validate', $this->req_body( $state['key'], $this->stored_email() ) );
		/*
		 * A 404 is definitive only when it carries one of the two details the
		 * server sends for it: the key was deleted, or the seller freed this site's
		 * seat. Any other 404 (a proxy whitelist vhost ending in `return 404`, a
		 * wrong server URL, a server move) is not the server speaking, so it is
		 * treated like an unreachable server: keep the licence, retry sooner.
		 */
		$not_definitive_404 = ! is_wp_error( $r ) && 404 === $r['code'] && ! (
			isset( $r['json']['detail'] ) && is_string( $r['json']['detail'] )
			&& in_array( $r['json']['detail'], array( 'Unknown license key for this product', 'Instance not activated' ), true )
		);
		if ( is_wp_error( $r ) || $r['code'] >= 500 || $not_definitive_404 ) {
			$this->schedule( 6 * HOUR_IN_SECONDS ); // server unreachable — retry sooner, keep working
			return false;
		}
		$status = isset( $r['json']['status'] ) ? $r['json']['status'] : '';
		if ( 'ok' === $status ) {
			/*
			 * Only overwrite with a licence this site can verify. This runs
			 * unattended on a site that is already working, so anything able to
			 * answer an HTTP request — a hostile proxy, a poisoned DNS answer, a
			 * captive portal, a pre_http_request filter — could otherwise hand
			 * back a licence-shaped payload that replaces a good licence and
			 * then fails verification on the next read. That is a paying
			 * customer de-licensed by a stranger, and the exact promise
			 * offline-first exists to keep.
			 *
			 * An unverifiable answer is treated as NO answer: not stored, not
			 * cleared. Clearing would hand an attacker the de-licensing the
			 * signature check just denied them; the existing licence keeps
			 * working until it expires on its own terms. Only the definitive
			 * server answers below (revoked/refunded/a 404 with a known detail) remove a licence.
			 */
			if ( isset( $r['json']['license'] ) && is_array( $r['json']['license'] )
				&& self::verify_signed( $r['json']['license'], $this->cfg['public_key'] ) ) {
				$state['license'] = $r['json']['license']; // picks up renewals / tier changes
				unset( $state['mac'] );                     // 1.3.17 and 1.3.18 kept it in the row
				update_option( $this->option, $state, false );
				// The server signs afresh on every re-check (a new issued_at); this answer was
				// just verified in full, so the next page view need not verify it again.
				$this->remember( $this->license_mac( $state['license'] ) );
			} else {
				$this->schedule( 6 * HOUR_IN_SECONDS ); // an "ok" without a licence we can verify is no answer
				return false;
			}
		} elseif ( in_array( $status, array( 'revoked', 'refunded' ), true ) || 404 === $r['code'] ) {
			unset( $state['license'] ); // definitive server answer (a 404 reaching here carries a known detail): no longer licensed here
			update_option( $this->option, $state, false );
		} else {
			$this->schedule( 6 * HOUR_IN_SECONDS ); // a 429, a 200 that isn't JSON: no answer, keep working
			return false;
		}
		// Entitlement to updates can change with the licence (a renewal restores
		// it, a refund removes it), so the cached update answer is stale now.
		delete_site_transient( 'signet_upd_' . $this->cfg['product'] . '_' . $this->cfg['version'] );
		$this->forget();
		$this->schedule();
		return true;
	}

	private function schedule( $in = null ) {
		wp_clear_scheduled_hook( $this->hook );
		/*
		 * random_int(), not wp_rand().
		 *
		 * wp_rand() is defined in wp-includes/pluggable.php, which WordPress
		 * loads AFTER plugins. The constructor calls schedule() as soon as a
		 * licence is stored and no cron event is pending, and the normal shape
		 * for a plugin is to construct its client while loading — so this was a
		 * fatal on every page load, white-screening the site. It hid because it
		 * needs a stored licence AND a missing cron event, which is precisely
		 * the state a customer lands in on the update that first stores one.
		 *
		 * Everything else here is safe: wp_clear_scheduled_hook,
		 * wp_next_scheduled and wp_schedule_single_event all live in
		 * wp-includes/cron.php, which loads before plugins. random_int() is core
		 * PHP 7+, so it is available whenever this runs.
		 */
		// ponytail: chained single events give the 3–7 day jitter for free
		$delay = null !== $in ? $in : 3 * DAY_IN_SECONDS + random_int( 0, 4 * DAY_IN_SECONDS );
		wp_schedule_single_event( time() + $delay, $this->hook );
	}

	/* ---- update delivery -------------------------------------------------- */

	private function package_url() {
		// Live endpoint (not the 15-min signed URL): WP may download days after the
		// update check, and this URL re-checks the license at click time. No key in
		// it: WordPress prints this URL on the update screen. download_package()
		// sends the key in a header instead.
		return add_query_arg( array(
			'product'  => $this->cfg['product'],
			'channel'  => $this->cfg['channel'],
			'instance' => $this->update_seat(),  // which site got it: the release's "downloaded by"
		), $this->cfg['server'] . '/v1/update/download' );
	}

	/** The seat update checks and downloads name: the licensed site's (see update_identity()). */
	private function update_seat() {
		$id = $this->update_identity();
		return $id ? $id['seat'] : $this->seat();
	}

	/**
	 * Downloads this product's update with the licence key in a header.
	 *
	 * The key used to ride in the package URL, which WordPress shows as
	 * "Downloading update from ..." and proxies write to their logs, so it ended
	 * up in screenshots and support threads. This filter runs before WordPress
	 * fetches the package (auto-updates and WP-CLI included) and fetches it
	 * itself. Redirects are followed by hand so the key reaches the licence
	 * server only, never the storage host a redirect points at.
	 */
	public function download_package( $reply, $package, $upgrader = null ) {
		$ours = $this->cfg['server'] . '/v1/update/download?product=' . $this->cfg['product'] . '&';
		if ( false !== $reply || ! is_string( $package ) || 0 !== strpos( $package, $ours ) ) {
			return $reply;
		}
		$id    = $this->update_identity();
		$state = $this->state();
		if ( ! $id && ! empty( $state['key'] ) ) {
			// No active licence, but a key: ask anyway, so the update screen shows the
			// server's reason (expired, refunded) instead of WordPress's bare "Download failed."
			$id = array( 'key' => $state['key'], 'seat' => $this->seat() );
		}
		if ( ! $id ) {
			return $reply;
		}
		if ( isset( $upgrader->skin ) ) {
			$upgrader->skin->feedback( 'downloading_package', $package );  // WordPress's own line, safe to show now
		}
		$file    = wp_tempnam( $package );
		// The package URL was built at the update check, maybe hours ago and for another
		// site of the network; the seat it names must belong to the key sent now.
		$url     = preg_replace( '/([?&]instance=)[^&]*/', '${1}' . rawurlencode( $id['seat'] ), $package );
		$headers = array( 'X-License-Key' => $id['key'] );
		for ( $hops = 0; $hops < 5; $hops++ ) {
			$r    = wp_safe_remote_get( $url, array(
				'timeout'     => 300,
				'stream'      => true,
				'filename'    => $file,
				'redirection' => 0,
				'headers'     => $headers,
			) );
			$code = is_wp_error( $r ) ? 0 : (int) wp_remote_retrieve_response_code( $r );
			$next = $code >= 300 && $code < 400 ? wp_remote_retrieve_header( $r, 'location' ) : '';
			if ( ! is_string( $next ) || '' === $next ) {
				break;
			}
			$url     = WP_Http::make_absolute_url( $next, $url );  // a proxy may send a relative Location
			$headers = array();
		}
		if ( is_wp_error( $r ) || 200 !== $code ) {
			/*
			 * Shaped like core's own failure ("Download failed. <why>"), with the
			 * server's reason when it sent one: a refused download streams its small
			 * JSON answer ("License expired. Renew to receive updates.") into $file.
			 */
			$why = is_wp_error( $r ) ? $r->get_error_message() : trim( wp_remote_retrieve_response_message( $r ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local temp file this method just wrote.
			$body = ! is_wp_error( $r ) && is_file( $file ) ? json_decode( (string) file_get_contents( $file, false, null, 0, 4096 ), true ) : null;
			if ( isset( $body['detail'] ) && is_string( $body['detail'] ) ) {
				$why = $body['detail'];
			}
			wp_delete_file( $file );
			return new WP_Error( 'download_failed',
				isset( $upgrader->strings['download_failed'] ) ? $upgrader->strings['download_failed'] : 'Download failed.', $why );
		}
		return $file;
	}

	/**
	 * The server's answer for the version installed now.
	 *
	 * The check also tells the server what this site runs, which is how a release
	 * shows "installed on N sites". Cached per version, so the first check after an
	 * update reports the new version at once instead of hours later.
	 *
	 * @param string|null $installed Version on disk; null means this object's own.
	 */
	private function update_info( $installed = null ) {
		$installed = null === $installed ? $this->cfg['version'] : $installed;
		$tkey      = 'signet_upd_' . $this->cfg['product'] . '_' . $installed;

		// "Check again" on the updates screen must actually check again. Without
		// this, a release published moments ago stays invisible for up to six
		// hours and the button appears to do nothing — the cached answer is
		// often a "no releases" 0 from before the release existed. Only for someone
		// who may update plugins: from anyone else it would skip the cache at will.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$force = ! empty( $_GET['force-check'] ) && current_user_can( 'update_plugins' );

		$id   = $this->update_identity();
		$fkey = $tkey . '|' . ( $id ? $id['seat'] : '' );
		if ( array_key_exists( $fkey, $this->fresh ) ) {
			return $this->fresh[ $fkey ];  // asked already in this request, forced or not
		}
		if ( ! $force ) {
			$cached = get_site_transient( $tkey );
			if ( false !== $cached ) {
				return $cached ? $cached : null;
			}
		}
		$state = $this->state();
		$url   = add_query_arg( array(
			'product'  => $this->cfg['product'],
			'version'  => $installed,
			'channel'  => $this->cfg['channel'],
			'instance' => $id ? $id['seat'] : $this->seat(),
		), $this->cfg['server'] . '/v1/update' );
		// The key in a header, as for downloads: query strings end up in proxy logs.
		$r    = wp_remote_get( $url, array(
			'timeout' => 5,
			'headers' => array( 'X-License-Key' => $id ? $id['key'] : ( isset( $state['key'] ) ? $state['key'] : '' ) ),
		) );
		$info = ( ! is_wp_error( $r ) && 200 === wp_remote_retrieve_response_code( $r ) )
			? json_decode( wp_remote_retrieve_body( $r ), true ) : null;
		// Network-wide on multisite, like the update list it feeds: activating on a
		// subsite must clear the answer the main site cached. One option on a single site.
		set_site_transient( $tkey, $info ? $info : 0, 6 * HOUR_IN_SECONDS );
		$this->fresh[ $fkey ] = $info;
		return $info;
	}

	public function inject_update( $transient ) {
		if ( ! is_object( $transient ) || ! $this->update_identity() ) {
			return $transient;
		}
		$file = plugin_basename( $this->cfg['plugin_file'] );
		/*
		 * The version on disk, as WordPress just read it from the plugin header.
		 * Not $this->cfg['version']: right after an update WordPress checks again
		 * in the same request (upgrader_process_complete -> wp_update_plugins),
		 * while this object still holds the old version, so the update it had
		 * just installed was offered again until the next check, hours later.
		 */
		$installed = isset( $transient->checked[ $file ] ) && is_string( $transient->checked[ $file ] )
			? $transient->checked[ $file ]
			: $this->cfg['version'];

		$info = $this->update_info( $installed );
		// Never trust the body's shape: a 200 carrying an unexpected payload
		// would otherwise warn on every admin page and compare against null.
		if ( empty( $info['latest'] ) || ! is_string( $info['latest'] ) ) {
			return $transient;
		}

		if ( version_compare( $info['latest'], $installed, '<=' ) ) {
			/*
			 * Up to date — and WordPress still needs to hear about it.
			 *
			 * The Plugins screen decides whether a plugin supports updates by
			 * looking for it in `response` OR `no_update`
			 * (class-wp-plugins-list-table.php). In neither list means
			 * 'update-supported' => false, and the auto-update toggle is not
			 * rendered at all — no link, no explanation. Since a plugin is up to
			 * date almost always, populating only `response` meant customers
			 * could never enable auto-updates for the product they paid for.
			 */
			unset( $transient->response[ $file ] );  // a downgrade must not leave both set
			$transient->no_update[ $file ] = (object) array(
				'slug'        => dirname( $file ),
				'plugin'      => $file,
				'new_version' => $installed,
				'package'     => $this->package_url(),
				'url'         => '',
			);
			return $transient;
		}

		if ( version_compare( $info['latest'], $installed, '>' ) ) {
			$transient->response[ $file ] = (object) array(
				'slug'        => dirname( $file ),
				'plugin'      => $file,
				'new_version' => $info['latest'],
				'package'     => $this->package_url(),
				'url'         => isset( $info['changelog'] ) ? trim( (string) $info['changelog'] ) : '',
			);

			// Pass through anything richer the licence server chooses to send.
			// WordPress renders these itself; absent fields simply do not appear.
			foreach ( array( 'tested', 'requires', 'requires_php', 'icons', 'banners', 'banners_rtl', 'upgrade_notice' ) as $field ) {
				if ( ! empty( $info[ $field ] ) ) {
					$transient->response[ $file ]->$field = $info[ $field ];
				}
			}
		}
		return $transient;
	}

	public function plugin_info( $res, $action, $args ) {
		$slug = dirname( plugin_basename( $this->cfg['plugin_file'] ) );
		if ( 'plugin_information' !== $action || ! isset( $args->slug ) || $args->slug !== $slug ) {
			return $res;
		}
		$info = $this->update_info();
		if ( empty( $info['latest'] ) || ! is_string( $info['latest'] ) ) {
			return $res;
		}
		// No download_link: this modal only ever describes an update, and WordPress
		// takes the package from the update transient. Including it would put the
		// licence key on a second surface for no functional gain.
		$out = array(
			'name'    => $this->cfg['name'],
			'slug'    => $slug,
			'version' => $info['latest'],
		);

		// WordPress echoes `author` through links_add_target() and wp_kses(), so an
		// anchor is the expected shape here -- there is no separate author-url field
		// on this screen. Signet keeps the two apart; they are joined for WordPress.
		if ( ! empty( $info['author'] ) ) {
			$out['author'] = ! empty( $info['author_url'] )
				? sprintf(
					'<a href="%s">%s</a>',
					esc_url( $info['author_url'] ),
					esc_html( $info['author'] )
				)
				: esc_html( $info['author'] );
		}

		foreach ( array( 'homepage', 'requires', 'tested', 'requires_php', 'last_updated' ) as $field ) {
			if ( ! empty( $info[ $field ] ) && is_string( $info[ $field ] ) ) {
				$out[ $field ] = $info[ $field ];
			}
		}

		// Banners are the modal's header image. Icons are not read on this screen --
		// they belong to the update transient, which already passes them through.
		if ( ! empty( $info['banners'] ) && is_array( $info['banners'] ) ) {
			$out['banners'] = $info['banners'];
		}

		$sections = ( ! empty( $info['sections'] ) && is_array( $info['sections'] ) )
			? array_filter( $info['sections'], 'is_string' )
			: array();

		// An empty changelog URL would otherwise render <a href="">Changelog</a>,
		// a dead link in the one place a customer looks before updating.
		$changelog_url = isset( $info['changelog'] ) ? trim( (string) $info['changelog'] ) : '';

		if ( '' !== $changelog_url ) {
			$link = sprintf(
				'<p><a href="%s" target="_blank" rel="noopener">%s</a></p>',
				esc_url( $changelog_url ),
				esc_html__( 'View the full changelog', 'signet-sdk' )
			);
			// Inline entry first, then the link out -- the reader wants the notes,
			// not the navigation.
			$sections['changelog'] = isset( $sections['changelog'] )
				? $sections['changelog'] . $link
				: $link;
		}

		if ( empty( $sections ) ) {
			$sections['changelog'] = '<p>'
				. esc_html__( 'No changelog was published for this release.', 'signet-sdk' )
				. '</p>';
		}

		$out['sections'] = $sections;

		return (object) $out;
	}

	/* ---- settings page ---------------------------------------------------- */

	/**
	 * Provenance of this copy, if Signet marked it when it was served.
	 *
	 * Every archive downloaded through /v1/update carries one extra file naming
	 * the licence that pulled it. Showing the reference is the entire deterrent:
	 * a customer who can see their copy is identifiable behaves differently from
	 * one who cannot.
	 *
	 * Absence is the ORDINARY case, not an error — the purchase archive has none
	 * and neither does any local build, so this returns array() and the UI shows
	 * nothing rather than an empty row.
	 *
	 * @return array{build?:string,issued?:string,ref?:string}
	 */
	public function provenance() {
		if ( empty( $this->cfg['plugin_file'] ) ) {
			return array();
		}
		$path = dirname( $this->cfg['plugin_file'] ) . '/signet-provenance.php';
		if ( ! is_readable( $path ) ) {
			return array();
		}
		// This is data from a server landing inside the plugin directory. Anything
		// other than a plain array of scalars is ignored rather than trusted.
		$data = include $path;
		if ( ! is_array( $data ) ) {
			return array();
		}
		$out = array();
		foreach ( array( 'build', 'issued', 'ref' ) as $k ) {
			if ( isset( $data[ $k ] ) && is_scalar( $data[ $k ] ) ) {
				$out[ $k ] = (string) $data[ $k ];
			}
		}
		// A ref is 12 hex characters. Anything long enough to be a licence key is
		// not one, and must never be rendered as though it were.
		if ( isset( $out['ref'] ) && strlen( $out['ref'] ) > 16 ) {
			unset( $out['ref'] );
		}
		return $out;
	}

	/** Licence key with the middle blanked — safe to show on screen or in a screenshot. */
	public function masked_key() {
		$state = $this->state();
		$key   = isset( $state['key'] ) ? $state['key'] : '';
		if ( strlen( $key ) < 12 ) {
			return '';
		}
		return substr( $key, 0, 5 ) . str_repeat( '•', 14 ) . substr( $key, -5 );
	}

	public function register_settings_page() {
		add_options_page(
			$this->cfg['name'] . ' License', $this->cfg['name'] . ' License',
			'manage_options', $this->option, array( $this, 'render_settings_page' )
		);
	}

	public function render_settings_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$notice = '';
		if ( isset( $_POST['signet_action'] ) && check_admin_referer( $this->option ) ) {
			if ( 'activate' === $_POST['signet_action'] ) {
				// Guarded: submitting the activate action with no key in the
				// body reached wp_unslash( null ) and warned on PHP 8.
				//
				// The email is sent when given. activate() has always forwarded
				// it, but this page never collected one — so turning on
				// server-side email verification would have broken every site
				// using the bundled UI, needing exactly the client release that
				// forwarding it was meant to avoid.
				// The box no longer shows the stored key; left empty, it means that key.
				$typed  = sanitize_text_field( wp_unslash( $_POST['signet_key'] ?? '' ) );
				$stored = $this->state();
				$r      = $this->activate(
					'' === $typed && isset( $stored['key'] ) ? $stored['key'] : $typed,
					sanitize_email( wp_unslash( $_POST['signet_email'] ?? '' ) )
				);
				$notice = is_wp_error( $r )
					? '<div class="notice notice-error"><p>' . esc_html( $r->get_error_message() ) . '</p></div>'
					: '<div class="notice notice-success"><p>' . esc_html__( 'License activated.', 'signet-sdk' ) . '</p></div>';
			} elseif ( 'refresh' === $_POST['signet_action'] ) {
				$notice = $this->revalidate()
					? '<div class="notice notice-success"><p>' . esc_html__( 'Checked with the license server.', 'signet-sdk' ) . '</p></div>'
					: '<div class="notice notice-warning"><p>' . esc_html__( 'The license server gave no clear answer (unreachable or busy). Nothing changed; it will try again later.', 'signet-sdk' ) . '</p></div>';
			} else {
				$this->deactivate();
				$notice = '<div class="notice notice-success"><p>' . esc_html__( 'License deactivated.', 'signet-sdk' ) . '</p></div>';
			}
		}
		$state  = $this->state();
		$p      = $this->license();
		if ( $p && $this->is_active() ) {
			$until = isset( $p['updates_until'] ) ? (int) $p['updates_until'] : 0;
			if ( $until ) {
				$status = sprintf(
					$until >= time()
						/* translators: 1: plan name, 2: date */
						? esc_html__( 'Active: %1$s plan, updates until %2$s', 'signet-sdk' )
						/* translators: 1: plan name, 2: date */
						: esc_html__( 'Active: %1$s plan, updates ended %2$s', 'signet-sdk' ),
					esc_html( $p['plan'] ), esc_html( gmdate( 'Y-m-d', $until ) ) );
			} else {
			$status = empty( $p['expires_at'] )
				/* translators: %s: plan name */
				? sprintf( esc_html__( 'Active: %s plan (lifetime)', 'signet-sdk' ), esc_html( $p['plan'] ) )
				/* translators: 1: plan name, 2: expiry date */
				: sprintf( esc_html__( 'Active: %1$s plan, expires %2$s', 'signet-sdk' ),
					esc_html( $p['plan'] ), esc_html( gmdate( 'Y-m-d', $p['expires_at'] ) ) );
			}
		} elseif ( $p ) {
			$status = esc_html__( 'Expired', 'signet-sdk' );
		} elseif ( empty( $state['key'] ) ) {
			$status = esc_html__( 'Not activated', 'signet-sdk' );
		} else {
			$status = esc_html__( 'Invalid on this site', 'signet-sdk' );
		}
		// Both are markup this method built itself, with every value that came
		// from outside already passed through esc_html above.
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Composed here; dynamic parts escaped at source.
		echo '<div class="wrap"><h1>'
			/* translators: %s: product name */
			. esc_html( sprintf( __( '%s License', 'signet-sdk' ), $this->cfg['name'] ) ) . '</h1>' . $notice;
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Literals plus esc_html'd plan name.
		echo '<p>' . esc_html__( 'Status:', 'signet-sdk' ) . ' <strong>' . $status . '</strong></p>';
		$masked = $this->masked_key();
		if ( '' !== $masked ) {
			echo '<p>' . esc_html__( 'Key:', 'signet-sdk' ) . ' <code>' . esc_html( $masked ) . '</code></p>';
			// Asks the server now instead of at the next background check: picks up a
			// renewal, an upgrade or a refund at once.
			echo '<form method="post">';
			wp_nonce_field( $this->option );
			echo '<input type="hidden" name="signet_action" value="refresh">';
			submit_button( esc_html__( 'Refresh', 'signet-sdk' ), 'secondary', 'signet_refresh', false );
			echo '</form>';
		}
		echo '<form method="post">';
		wp_nonce_field( $this->option );
		if ( $p && $this->is_active() ) {
			echo '<input type="hidden" name="signet_action" value="deactivate">';
			submit_button( esc_html__( 'Deactivate', 'signet-sdk' ), 'secondary' );
		} else {
			// Never the full stored key: it would show in screenshots and support
			// threads. Left empty, the box means the stored key (see above).
			echo '<p><input type="text" name="signet_key" class="regular-text" placeholder="'
				. esc_attr( '' !== $masked ? $masked : 'XXXXX-XXXXX-XXXXX-XXXXX-XXXXX' ) . '" value=""></p>';
			// Optional, and only checked by the server when non-empty — an
			// existing customer whose stored address differs is never locked out.
			echo '<p><input type="email" name="signet_email" class="regular-text" placeholder="'
				. esc_attr__( 'Purchase email (optional)', 'signet-sdk' ) . '" value="'
				. esc_attr( $this->stored_email() ) . '"></p>';
			echo '<input type="hidden" name="signet_action" value="activate">';
			submit_button( esc_html__( 'Activate', 'signet-sdk' ) );
		}
		echo '</form>';

		// "This copy", and nothing else — no warning, no mention of tracing. A
		// customer who can see their copy is identifiable behaves differently
		// from one who cannot, and that is the whole of it; anything more
		// pointed would be accusing a paying customer of something.
		$prov = $this->provenance();
		if ( ! empty( $prov['ref'] ) ) {
			printf(
				'<p class="description">%s <code>%s</code>%s</p>',
				esc_html__( 'This copy', 'signet-sdk' ),
				esc_html( $prov['ref'] ),
				empty( $prov['build'] ) ? '' : ' ' . esc_html( sprintf( 'build %s', $prov['build'] ) )
			);
		}
		echo '</div>';
	}
}
