<?php
/**
 * Runnable check for the parts of the SDK that fail silently.
 *
 *   php tests/sdk-smoke.php
 *
 * WordPress is stubbed rather than loaded — enough of it to construct the class
 * and exercise the two paths that went wrong without anyone noticing:
 *
 *   1. inject_update() populated `response` but never `no_update`, so the
 *      Plugins screen treated every licensed plugin as not supporting updates
 *      and hid the auto-update toggle whenever it was up to date, which is
 *      almost always. Invisible for months because nothing renders an error.
 *   2. render_settings_page() is the default UI handed to every new product,
 *      and a typo in it is a white screen on a customer's licence page.
 *
 * Exits non-zero on failure, so it can gate a release.
 */

define( 'ABSPATH', true );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'MINUTE_IN_SECONDS', 60 );

$OPTS  = array();
$TRANS = array();
$HTTP  = null;

// The saved home address (Settings > General) and the one home_url() serves; they
// differ on a translated domain under WPML or Polylang.
$HOME   = 'https://mysite.com';
$SERVED = 'https://mysite.com';
function get_option( $k, $d = array() ) { global $OPTS, $HOME; return $OPTS[ $k ] ?? ( 'home' === $k ? $HOME : $d ); }
function update_option( $k, $v, $a = false ) { global $OPTS; $OPTS[ $k ] = $v; return true; }
function delete_option( $k ) { global $OPTS; unset( $OPTS[ $k ] ); }
function get_transient( $k ) { global $TRANS; return $TRANS[ $k ] ?? false; }
function set_transient( $k, $v, $t = 0 ) { global $TRANS; $TRANS[ $k ] = $v; return true; }
function delete_transient( $k ) { global $TRANS; unset( $TRANS[ $k ] ); }
function get_site_transient( $k ) { return get_transient( $k ); }  // one store: the network-wide cache
function set_site_transient( $k, $v, $t = 0 ) { return set_transient( $k, $v, $t ); }
function delete_site_transient( $k ) { delete_transient( $k ); }
function add_action() {}
// A real filter chain (priority order, $reply passed along), so the order of
// upgrader_pre_download callbacks can be tested.
$FILTERS = array();
function add_filter( $tag, $cb, $prio = 10, $n = 1 ) { $GLOBALS['FILTERS'][ $tag ][ $prio ][] = array( $cb, $n ); return true; }
function apply_filters( $tag, $value, ...$args ) {
	$chain = $GLOBALS['FILTERS'][ $tag ] ?? array();
	ksort( $chain );
	foreach ( $chain as $cbs ) {
		foreach ( $cbs as list( $cb, $n ) ) {
			$value = call_user_func_array( $cb, array_slice( array_merge( array( $value ), $args ), 0, $n ) );
		}
	}
	return $value;
}
function is_admin() { return false; }
/*
 * Cron stubs track real state. They used to answer "already scheduled" always,
 * which meant the constructor never reached schedule() and a fatal in there was
 * invisible to every test in this file.
 */
$SCHEDULED = true;
function wp_next_scheduled() { global $SCHEDULED; return $SCHEDULED ? time() + 99999 : false; }
function wp_schedule_single_event() { global $SCHEDULED; $SCHEDULED = true; return true; }
function home_url() { return $GLOBALS['SERVED']; }
function get_bloginfo( $s = '' ) { return 'My Site'; }
function wp_clear_scheduled_hook() { global $SCHEDULED; $SCHEDULED = false; }
/*
 * wp_rand() is deliberately NOT stubbed. It lives in wp-includes/pluggable.php,
 * which WordPress loads AFTER plugins — so it genuinely does not exist while a
 * plugin is constructing its client, and defining it here would recreate the
 * blind spot that let a white-screen fatal ship.
 */
function plugin_basename( $f ) { return 'my-plugin/my-plugin.php'; }
function wp_json_encode( $v ) { return json_encode( $v ); }
function add_query_arg( $a, $u ) { return $u . '?' . http_build_query( $a ); }
function is_wp_error( $t ) { return $t instanceof WP_Error; }
function wp_remote_get( $u = '', $a = array() ) { global $HTTP, $GOT, $GOT_H; $GOT[] = $u; $GOT_H[] = $a['headers'] ?? array(); return $HTTP; }
$POSTED = array();
function wp_remote_post( $u = '', $a = array() ) { global $HTTP, $POSTED; $POSTED[] = json_decode( $a['body'] ?? 'null', true ); return $HTTP; }
function wp_remote_retrieve_response_code( $r ) { return $r['response']['code']; }
function wp_remote_retrieve_body( $r ) { return $r['body']; }
// package download: each call takes the next queued answer and records url + headers
$DL = array();
$DL_CALLS = array();
function wp_safe_remote_get( $u, $a = array() ) {
	global $DL, $DL_CALLS;
	$DL_CALLS[] = array( $u, $a['headers'] ?? array() );
	$r = array_shift( $DL );
	if ( isset( $a['filename'], $r['body'] ) ) {
		file_put_contents( $a['filename'], $r['body'] );  // 'stream' => true writes the body to the file
	}
	return $r;
}
function wp_remote_retrieve_header( $r, $h ) { return $r['headers'][ $h ] ?? ''; }
function wp_remote_retrieve_response_message( $r ) { return $r['response']['message'] ?? ''; }
$PKG = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'signet-smoke-pkg.zip';
function wp_tempnam( $f = '' ) { global $PKG; touch( $PKG ); return $PKG; }
$DELETED = array();
function wp_delete_file( $f ) { global $DELETED; $DELETED[] = $f; @unlink( $f ); }
class WP_Http {
	public static function make_absolute_url( $rel, $url ) {  // enough of core's for an absolute or root-relative Location
		if ( parse_url( $rel, PHP_URL_SCHEME ) ) {
			return $rel;
		}
		$u = parse_url( $url );
		return $u['scheme'] . '://' . $u['host'] . ( isset( $u['port'] ) ? ':' . $u['port'] : '' ) . $rel;
	}
}
$CAN = true;
function current_user_can() { return $GLOBALS['CAN']; }
function check_admin_referer() { return true; }
function wp_nonce_field() {}
function submit_button( $t = '', $c = '' ) { echo '<button>' . esc_html( $t ) . '</button>'; }
function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function esc_html__( $s, $d = '' ) { return esc_html( $s ); }
function esc_attr__( $s, $d = '' ) { return esc_attr( $s ); }
function esc_html_e( $s, $d = '' ) { echo esc_html( $s ); }
function __( $s, $d = '' ) { return $s; }
function sanitize_text_field( $s ) { return trim( strip_tags( (string) $s ) ); }
function sanitize_email( $s ) { return trim( (string) $s ); }
function wp_unslash( $s ) { return $s; }

class WP_Error {
	private $msg;
	private $data;
	public function __construct( $c = '', $m = '', $d = '' ) { $this->msg = $m; $this->data = $d; }
	public function get_error_message() { return $this->msg; }
	public function get_error_data() { return $this->data; }
}

require __DIR__ . '/../class-signet-client.php';

/** is_active() needs a verified payload; overriding it isolates the branch under test. */
class Signet_Probe extends Signet_Client {
	public $active = true;  // null: the real check
	public function is_active() { return null === $this->active ? parent::is_active() : $this->active; }
}

$failures = 0;

function check( $label, $condition ) {
	global $failures;
	if ( ! $condition ) {
		$failures++;
	}
	printf( "  %-46s %s\n", $label, $condition ? 'ok' : 'FAIL' );
}

function make( $version, $public_key = null ) {
	return new Signet_Probe( array(
		'product'       => 'my-plugin',
		'server'        => 'https://s.test',
		'public_key'    => null === $public_key ? str_repeat( 'ab', 32 ) : $public_key,
		'plugin_file'   => '/plugins/my-plugin/my-plugin.php',
		'version'       => $version,
		'name'          => 'My Plugin',
		'settings_page' => false,
	) );
}

function inject( $active, $latest, $current, $on_disk = null ) {
	global $TRANS, $HTTP;
	$TRANS = array();  // the answer is cached for hours; each case needs a fresh one
	$HTTP  = array(
		'response' => array( 'code' => 200 ),
		'body'     => json_encode( array( 'latest' => $latest, 'changelog' => '' ) ),
	);
	$p         = make( $current );
	$p->active = $active;
	$f         = 'my-plugin/my-plugin.php';
	$t         = (object) array( 'response' => array(), 'no_update' => array() );
	if ( null !== $on_disk ) {
		$t->checked = array( $f => $on_disk );  // what WordPress read from the plugin header
	}
	$t = $p->inject_update( $t );
	return array( isset( $t->response[ $f ] ), isset( $t->no_update[ $f ] ) );
}

echo "inject_update — the auto-update toggle depends on this\n";
list( $r, $n ) = inject( true, '1.2.0', '1.2.0' );
check( 'up to date -> no_update only', $n && ! $r );
list( $r, $n ) = inject( true, '1.3.0', '1.2.0' );
check( 'update available -> response only', $r && ! $n );
list( $r, $n ) = inject( false, '1.3.0', '1.2.0' );
check( 'unlicensed -> neither (no entitlement)', ! $r && ! $n );
list( $r, $n ) = inject( true, '1.1.0', '1.2.0' );
check( 'server older -> not offered as an update', $n && ! $r );
// Right after updating 1.2.0 -> 1.3.0, WordPress re-checks in the same request while
// the old code (1.2.0) is still loaded; the file on disk already says 1.3.0.
list( $r, $n ) = inject( true, '1.3.0', '1.2.0', '1.3.0' );
check( 'just updated -> not offered again', $n && ! $r );

echo "
update tracking — what the release's installed / downloaded counts come from
";
$GOT = array();
list( $r, $n ) = inject( true, '1.3.0', '1.2.0' );
check( 'check names the site and its version', 1 === count( $GOT )
	&& false !== strpos( $GOT[0], 'instance=mysite.com' ) && false !== strpos( $GOT[0], 'version=1.2.0' ) );
// after updating, the same object checks again in the request: the new version must
// reach the server now, not from a cache made for the old one hours later
$p         = make( '1.2.0' );
$p->active = true;
$t         = (object) array( 'response' => array(), 'no_update' => array(),
	'checked' => array( 'my-plugin/my-plugin.php' => '1.3.0' ) );
$GOT       = array();
$t         = $p->inject_update( $t );
check( 'just updated -> reports the new version at once', 1 === count( $GOT )
	&& false !== strpos( $GOT[0], 'version=1.3.0' ) );
$p->inject_update( (object) array( 'response' => array(), 'no_update' => array(),
	'checked' => array( 'my-plugin/my-plugin.php' => '1.3.0' ) ) );
check( 'same version -> cached, no second call', 1 === count( $GOT ) );
// ?force-check=1 skips that cache, but only for someone who may update plugins
$_GET['force-check'] = '1';
$CAN = false;
$p->inject_update( (object) array( 'response' => array(), 'no_update' => array(),
	'checked' => array( 'my-plugin/my-plugin.php' => '1.3.0' ) ) );
check( 'force-check from a visitor -> still cached', 1 === count( $GOT ) );
$CAN = true;
$p = make( '1.2.0' );  // a new request: "Check again" reloads the page
$t = (object) array( 'response' => array(), 'no_update' => array(), 'checked' => array( 'my-plugin/my-plugin.php' => '1.3.0' ) );
$p->inject_update( $t );
check( 'force-check from an admin -> checks again', 2 === count( $GOT ) );
// WordPress saves the update list twice in that request; the second save asked again.
$p->inject_update( $t );
check( 'and asks only once in that request', 2 === count( $GOT ) );
unset( $_GET['force-check'] );
$OPTS  = array( 'signet_my-plugin' => array( 'key' => 'AERY-11111-22222-33333' ) );
$TRANS = array();
$GOT   = array();
$GOT_H = array();
inject( true, '1.3.0', '1.2.0' );
check( 'update check: key in a header, not the URL', 1 === count( $GOT )
	&& false === strpos( $GOT[0], 'AERY' ) && false === strpos( $GOT[0], 'license_key' )
	&& 'AERY-11111-22222-33333' === ( $GOT_H[0]['X-License-Key'] ?? '' ) );
$OPTS = array();
list( $r, $n ) = inject( true, '1.3.0', '1.2.0' );
$p   = make( '1.2.0' );
$p->active = true;
$t   = $p->inject_update( (object) array( 'response' => array(), 'no_update' => array() ) );
check( 'download link names the site', isset( $t->response['my-plugin/my-plugin.php'] )
	&& false !== strpos( $t->response['my-plugin/my-plugin.php']->package, 'instance=mysite.com' ) );

echo "\npackage download: WordPress prints the package URL, so the key goes in a header\n";
$OPTS['signet_my-plugin'] = array( 'key' => 'AERY-11111-22222-33333' );
$pkg = $p->inject_update( (object) array( 'response' => array(), 'no_update' => array() ) )
	->response['my-plugin/my-plugin.php']->package;
check( 'package URL carries no key', false === strpos( $pkg, 'AERY' ) && false === strpos( $pkg, 'license_key' ) );
$DL_CALLS = array();
check( 'another plugin\'s package -> untouched', false === $p->download_package( false, 'https://other.test/x.zip' )
	&& array() === $DL_CALLS );
check( 'already handled -> untouched', 'x' === $p->download_package( 'x', $pkg ) );
$DL = array(
	array( 'response' => array( 'code' => 302 ), 'headers' => array( 'location' => 'https://bucket.test/f.zip?sig=1' ) ),
	array( 'response' => array( 'code' => 200 ), 'headers' => array() ),
);
$got = $p->download_package( false, $pkg );
check( 'ours -> fetched with the key in a header', $PKG === $got
	&& $pkg === $DL_CALLS[0][0] && 'AERY-11111-22222-33333' === ( $DL_CALLS[0][1]['X-License-Key'] ?? '' ) );
check( 'redirect to storage -> no key sent there', 'https://bucket.test/f.zip?sig=1' === $DL_CALLS[1][0]
	&& array() === $DL_CALLS[1][1] );
$DL_CALLS = array();
$DL       = array(
	array( 'response' => array( 'code' => 302 ), 'headers' => array( 'location' => '/files/f.zip' ) ),
	array( 'response' => array( 'code' => 200 ), 'headers' => array() ),
);
$got = $p->download_package( false, $pkg );
check( 'relative redirect -> resolved, no key sent', $PKG === $got
	&& 'https://s.test/files/f.zip' === $DL_CALLS[1][0] && array() === $DL_CALLS[1][1] );
$DL      = array( array( 'response' => array( 'code' => 403, 'message' => 'Forbidden' ), 'headers' => array(),
	'body' => '{"detail":"License expired. Renew to receive updates."}' ) );
$DELETED = array();
$got     = $p->download_package( false, $pkg );
// Shaped like core's failure, so WordPress shows "Download failed. <the server's reason>".
check( 'refused -> the server reason, temp file removed', is_wp_error( $got )
	&& 'Download failed.' === $got->get_error_message()
	&& 'License expired. Renew to receive updates.' === $got->get_error_data()
	&& array( $PKG ) === $DELETED && ! is_file( $PKG ) );
$DL  = array( array( 'response' => array( 'code' => 403, 'message' => 'Forbidden' ), 'headers' => array(),
	'body' => '<html>403</html>' ) );
$got = $p->download_package( false, $pkg );
check( 'refused without a reason -> the status text', is_wp_error( $got ) && 'Forbidden' === $got->get_error_data() );
// A customer site, 2026-11-18: another plugin's upgrader_pre_download filter returned
// false whatever it was given. Hooked at 10 we ran first, so it threw our
// download away and core fetched the package again without the key: a 404,
// shown as "Download failed. Not Found". Hooked last, we run after it.
$FILTERS = array();
add_filter( 'upgrader_pre_download', function () { return false; }, 20 );  // the culprit
$q = make( '1.2.0' );
$DL       = array( array( 'response' => array( 'code' => 200 ), 'headers' => array(), 'body' => 'zip' ) );
$DL_CALLS = array();
check( 'a later filter returning false cannot discard our download',
	$PKG === apply_filters( 'upgrader_pre_download', false, $pkg, null, array() ) && 1 === count( $DL_CALLS ) );
$OPTS = array();

echo "\nsettings page — the default UI for every new product\n";
$p = make( '1.2.0' );
ob_start();
$p->render_settings_page();
$html = ob_get_clean();
check( 'renders without fatal', '' !== $html );
check( 'shows a licence key field', str_contains( $html, 'name="signet_key"' ) );
check( 'collects the purchase email', str_contains( $html, 'name="signet_email"' ) );
check( 'says it is not activated', str_contains( $html, 'Not activated' ) );

echo "\nprovenance — absence must be ordinary, not an error\n";
check( 'no file -> empty array', array() === $p->provenance() );
check( 'masked_key empty when unlicensed', '' === $p->masked_key() );

echo "\ndamaged option rows read as no licence, without a TypeError\n";
foreach ( array(
	'a serialized object' => (object) array( 'key' => 'AERY-11111-22222-33333' ),
	'a non-string key'    => array( 'key' => array( 'AERY' ), 'license' => array() ),
	'a string license'    => array( 'key' => 'AERY-11111-22222-33333', 'license' => 'oops' ),
) as $what => $row ) {
	$OPTS = array( 'signet_my-plugin' => $row );
	$q    = new Signet_Client( array( 'product' => 'my-plugin', 'server' => 'https://s.test', 'public_key' => str_repeat( 'ab', 32 ),
		'plugin_file' => '/plugins/my-plugin/my-plugin.php', 'version' => '1.2.0', 'name' => 'My Plugin', 'settings_page' => false ) );
	try {
		ob_start();
		$q->render_settings_page();
		ob_end_clean();
		check( "$what -> no licence, page renders", null === $q->license() && false === $q->is_active() );
	} catch ( Throwable $e ) {
		ob_end_clean();
		check( "$what -> no licence, page renders (" . get_class( $e ) . ')', false );
	}
}
$OPTS = array();

echo "\nconstruction — plugins load BEFORE pluggable.php\n";
/*
 * The shape every product uses: the plugin constructs its client while loading.
 * At that moment wp-includes/pluggable.php has not been included, so anything it
 * defines — wp_rand() among them — does not exist. The constructor calls
 * schedule() as soon as a licence is stored and no cron event is pending, which
 * is exactly the state a customer lands in on the update that first stores one.
 * That combination white-screened a live site.
 */
$GLOBALS['SCHEDULED'] = false;                       // no cron event yet
$OPTS['signet_my-plugin'] = array( 'key' => 'AERY-11111-22222-33333' );
$booted = true;
$why    = '';
try {
    make( '1.2.0' );
} catch ( Throwable $e ) {
    $booted = false;
    $why    = $e->getMessage();
}
check( 'constructs with a licence stored and no cron event', $booted );
if ( ! $booted ) {
    echo "      -> $why\n";
}
check( 'and it scheduled the revalidation', true === $GLOBALS['SCHEDULED'] );
$OPTS = array();
$GLOBALS['SCHEDULED'] = true;

/*
 * Static guard for the whole class of bug.
 *
 * The list is PARSED from the real wp-includes/pluggable.php, not typed out
 * here. A hand-written list only catches what someone remembered to add, which
 * is the same failure shape as the wp_rand stub — and it showed: the first
 * version of this check omitted check_admin_referer(), so it passed a file that
 * calls one. Caught by a plugin maintainer who derived theirs from the source.
 *
 * The rule is NOT "no pluggable function anywhere" — that was the documented
 * claim and it was wrong. It is "nothing reachable while plugins are loading".
 * Admin-render-only calls are allowlisted individually, with the reason.
 */
$allowed = array(
    // Only reachable from render_settings_page(), hooked on admin_menu — which
    // cannot run before pluggable.php. Admin form handling without the nonce
    // API is not a realistic alternative.
    'check_admin_referer',
);

$pluggable_src = getenv( 'WP_PLUGGABLE' );
if ( ! $pluggable_src || ! is_readable( $pluggable_src ) ) {
    foreach ( glob( __DIR__ . '/../../../../*/wp-includes/pluggable.php' ) ?: array() as $cand ) {
        $pluggable_src = $cand;
        break;
    }
}
$derived = array();
if ( $pluggable_src && is_readable( $pluggable_src ) ) {
    preg_match_all( '/^\s*function\s+([a-z0-9_]+)\s*\(/mi', file_get_contents( $pluggable_src ), $m );
    $derived = array_unique( $m[1] );
}

$src_all  = file_get_contents( __DIR__ . '/../class-signet-client.php' );
$src_code = preg_replace( '#/\*.*?\*/#s', '', $src_all );          // block comments
$src_code = preg_replace( '#^\s*//.*$#m', '', $src_code );         // line comments
$used     = array();
foreach ( $derived as $fn ) {
    if ( in_array( $fn, $allowed, true ) ) {
        continue;
    }
    if ( preg_match( '/(?<![\w$>])' . preg_quote( $fn, '/' ) . '\s*\(/', $src_code ) ) {
        $used[] = $fn;
    }
}
// Never a silent pass: without a source to parse, this check proves nothing and
// must say so rather than reporting success.
check( sprintf( 'pluggable list derived from source (%d functions)', count( $derived ) ), count( $derived ) >= 30 );
check( 'calls no load-time pluggable function: ' . ( $used ? implode( ',', $used ) : 'none' ), ! $used );

echo "\nlicence writers — shape is not identity\n";
/*
 * Both writers used to accept a payload on shape alone. The costs were an
 * activation that reports success while the site stays locked, and — the one
 * that matters — a working licence destroyed by anything able to answer an HTTP
 * request, which is the path around the offline-first promise.
 *
 * Real keypairs, so the positive control proves genuine renewals still land
 * rather than a fix that simply refuses everything.
 */
$ours    = sodium_crypto_sign_keypair();
$theirs  = sodium_crypto_sign_keypair();
$our_pub = bin2hex( sodium_crypto_sign_publickey( $ours ) );

// Keys already alphabetical, so json_encode matches stable_json's ksort.
$payload = array( 'exp' => 4102444800, 'instance' => 'mysite.com', 'product' => 'my-plugin' );
// Sign an arbitrary payload, so a test can vary product/instance as well as key.
$sign_payload = function ( array $pl, $pair ) {
	return array(
		'payload' => $pl,
		'sig'     => bin2hex( sodium_crypto_sign_detached(
			Signet_Client::stable_json( $pl ),
			sodium_crypto_sign_secretkey( $pair )
		) ),
	);
};
$sign = function ( $pair ) use ( $payload, $sign_payload ) {
	return $sign_payload( $payload, $pair );
};
$genuine = $sign( $ours );
$forged  = $sign( $theirs );

$answer = function ( $body ) {
	global $HTTP;
	$HTTP = array( 'response' => array( 'code' => 200 ), 'body' => json_encode( $body ) );
};

// activate(): a forged licence must be refused, and nothing written.
global $OPTS;
$OPTS = array();
$p    = make( '1.2.0', $our_pub );
$answer( array( 'license' => $forged ) );
$res = $p->activate( 'AERY-11111-22222-33333' );
check( 'activate refuses an unverifiable licence', is_wp_error( $res ) );
check( 'activate stores nothing when it refuses', array() === $OPTS );

// activate(): correctly signed, but issued for somewhere else. A stranger cannot
// produce this — only we can, via a seat or instance bug — and storing it would
// report success on a site license() then refuses to unlock.
$OPTS = array();
$elsewhere = $sign_payload( array( 'exp' => 4102444800, 'instance' => 'someone-else.com', 'product' => 'my-plugin' ), $ours );
$answer( array( 'license' => $elsewhere ) );
$res = $p->activate( 'AERY-11111-22222-33333' );
check( 'activate refuses a licence bound to another site', is_wp_error( $res ) );
check( 'and says so distinctly', is_wp_error( $res ) && str_contains( $res->get_error_message(), 'does not match' ) );
check( 'nothing stored for the wrong site', array() === $OPTS );

$wrong_product = $sign_payload( array( 'exp' => 4102444800, 'instance' => 'mysite.com', 'product' => 'other-plugin' ), $ours );
$answer( array( 'license' => $wrong_product ) );
check( 'activate refuses a licence for another product', is_wp_error( $p->activate( 'AERY-11111-22222-33333' ) ) );

// activate(): a 422's detail is a list; the message must stay a string
$HTTP = array( 'response' => array( 'code' => 422 ), 'body' => json_encode( array( 'detail' => array( array( 'msg' => 'field required' ) ) ) ) );
$res  = $p->activate( 'AERY-11111-22222-33333' );
check( 'list detail -> string message', is_wp_error( $res ) && 'Activation failed' === $res->get_error_message() );

// activate(): the genuine one still works, or the guard above is just a wall.
$answer( array( 'license' => $genuine ) );
check( 'activate accepts a genuine licence', true === $p->activate( 'AERY-11111-22222-33333' ) );
$stored = get_option( 'signet_my-plugin', array() );
check( 'activate stores the genuine licence', isset( $stored['license'] ) && $stored['license'] === $genuine );

// The update answer is cached per installed version (update_info). Until 1.3.12
// activate() and revalidate() deleted an unversioned key nothing reads, so a
// stale "no update" from before the licence outlived activation by up to 6 hours.
$TRANS = array( 'signet_upd_my-plugin_1.2.0' => 0 );
$answer( array( 'license' => $genuine ) );
$p->activate( 'AERY-11111-22222-33333' );
check( 'activate clears the cached update answer', ! isset( $TRANS['signet_upd_my-plugin_1.2.0'] ) );

// revalidate(): a forged renewal must not replace a working licence...
$answer( array( 'status' => 'ok', 'license' => $forged ) );
$p->revalidate();
$after = get_option( 'signet_my-plugin', array() );
check( 'forged renewal leaves the licence untouched', $after['license'] === $genuine );

// ...and must not clear it either — that would hand over the de-licensing
// the signature check just denied.
check( 'forged renewal does not de-licence the site', isset( $after['license'] ) );

// revalidate(): a genuine renewal still lands.
$renewed = array(
	'payload' => array( 'exp' => 4102444801, 'instance' => 'mysite.com', 'product' => 'my-plugin' ),
);
$renewed['sig'] = bin2hex( sodium_crypto_sign_detached(
	Signet_Client::stable_json( $renewed['payload'] ),
	sodium_crypto_sign_secretkey( $ours )
) );
$answer( array( 'status' => 'ok', 'license' => $renewed ) );
$p->revalidate();
$after = get_option( 'signet_my-plugin', array() );
check( 'genuine renewal is stored', $after['license'] === $renewed );
$TRANS = array( 'signet_upd_my-plugin_1.2.0' => 0 );
$answer( array( 'status' => 'ok', 'license' => $renewed ) );
$p->revalidate();
check( 'renewal clears the cached update answer', ! isset( $TRANS['signet_upd_my-plugin_1.2.0'] ) );

// A definitive server answer still removes the licence — the fix must not
// turn revocation into a no-op.
$answer( array( 'status' => 'revoked' ) );
$p->revalidate();
check( 'revoked still clears the licence', ! isset( get_option( 'signet_my-plugin', array() )['license'] ) );

echo "\n404 handling: only the server's own two answers remove a licence\n";
$http = function ( $code, $body ) {
	global $HTTP;
	$HTTP = array( 'response' => array( 'code' => $code ), 'body' => $body );
};
$case = function ( $label, $code, $body, $expect_kept, $expect_answered ) use ( $genuine, $our_pub, $http ) {
	global $OPTS;
	$OPTS = array( 'signet_my-plugin' => array( 'key' => 'AERY-11111-22222-33333', 'license' => $genuine ) );
	$http( $code, $body );
	$answered = make( '1.2.0', $our_pub )->revalidate();
	$kept     = isset( get_option( 'signet_my-plugin', array() )['license'] );
	check( $label, $kept === $expect_kept && $answered === $expect_answered );
};
$case( '404 unknown key -> removed', 404, json_encode( array( 'detail' => 'Unknown license key for this product' ) ), false, true );
$case( '404 instance not activated -> removed', 404, json_encode( array( 'detail' => 'Instance not activated' ) ), false, true );
$case( '404 other detail -> kept, retry later', 404, json_encode( array( 'detail' => 'Not Found' ) ), true, false );
$case( '404 HTML body (nginx) -> kept, retry later', 404, '<html><body><h1>404 Not Found</h1></body></html>', true, false );
$case( '404 empty body -> kept, retry later', 404, '', true, false );
$case( '404 non-string detail -> kept', 404, json_encode( array( 'detail' => array( 'Instance not activated' ) ) ), true, false );
$case( '404 detail differing in case -> kept', 404, json_encode( array( 'detail' => 'instance not activated' ) ), true, false );
$case( '200 revoked -> removed', 200, json_encode( array( 'status' => 'revoked' ) ), false, true );
$case( '200 refunded -> removed', 200, json_encode( array( 'status' => 'refunded' ) ), false, true );
// 1.3.18: only a certain answer counts as answered, so a Refresh button can trust it.
$case( '200 ok, verified -> kept, answered', 200, json_encode( array( 'status' => 'ok', 'license' => $genuine ) ), true, true );
$case( '200 ok, unverifiable -> kept, not answered', 200,
	json_encode( array( 'status' => 'ok', 'license' => array( 'payload' => array( 'product' => 'my-plugin' ), 'sig' => '00' ) ) ), true, false );
$case( '200 not JSON (captive portal) -> not answered', 200, '<html>Sign in to Wi-Fi</html>', true, false );
$case( '429 -> kept, not answered', 429, json_encode( array( 'detail' => 'Too many requests' ) ), true, false );
// a network error is a WP_Error object, not an array: reading it as one is a fatal error
$OPTS = array( 'signet_my-plugin' => array( 'key' => 'AERY-11111-22222-33333', 'license' => $genuine ) );
$HTTP = new WP_Error( 'http_request_failed', 'cURL error 28: timed out' );
check( 'network error -> kept, no fatal', false === make( '1.2.0', $our_pub )->revalidate()
	&& isset( get_option( 'signet_my-plugin', array() )['license'] ) );
$OPTS = array( 'signet_my-plugin' => array( 'key' => 'AERY-11111-22222-33333', 'license' => $genuine ) );
$http( 404, '<html>404</html>' );
$GLOBALS['SCHEDULED'] = false;
make( '1.2.0', $our_pub )->revalidate();
check( 'unrecognised 404 reschedules the check', true === $GLOBALS['SCHEDULED'] );
$OPTS = array();

echo "\ntranslated domains: WPML and Polylang give each language its own domain\n";
// The site is mysite.com; its French pages are served from mysite.fr, where
// home_url() says mysite.fr. Before 1.3.16 the gate closed there, and a check run
// there asked about mysite.fr, heard "Instance not activated" and removed the licence.
$SERVED = 'https://mysite.fr';
$OPTS   = array( 'signet_my-plugin' => array( 'key' => 'AERY-11111-22222-33333', 'license' => $genuine ) );
check( 'licence holds on a translated domain', null !== make( '1.2.0', $our_pub )->license() );
$POSTED = array();
$answer( array( 'status' => 'ok', 'license' => $genuine ) );
make( '1.2.0', $our_pub )->revalidate();
check( 'check run there names the main domain', 'mysite.com' === ( $POSTED[0]['instance']['id'] ?? '' ) );
$TRANS = array();
$GOT   = array();
make( '1.2.0', $our_pub )->inject_update( (object) array( 'response' => array(), 'no_update' => array() ) );
check( 'update check there names the main domain', 1 === count( $GOT ) && str_contains( $GOT[0], 'instance=mysite.com' ) );
$OPTS   = array();
$POSTED = array();
$answer( array( 'license' => $genuine ) );
check( 'activating there binds the main domain', true === make( '1.2.0', $our_pub )->activate( 'AERY-11111-22222-33333' )
	&& 'mysite.com' === ( $POSTED[0]['instance']['id'] ?? '' ) );
// A site activated under a host its filter served keeps that seat, and the checks name it.
$served_seat = $sign_payload( array( 'exp' => 4102444800, 'instance' => 'mysite.fr', 'product' => 'my-plugin' ), $ours );
$OPTS        = array( 'signet_my-plugin' => array( 'key' => 'AERY-11111-22222-33333', 'license' => $served_seat ) );
check( 'an activation under the served host holds', null !== make( '1.2.0', $our_pub )->license() );
$POSTED = array();
$answer( array( 'status' => 'ok', 'license' => $served_seat ) );
make( '1.2.0', $our_pub )->revalidate();
check( 'and its check names that seat', 'mysite.fr' === ( $POSTED[0]['instance']['id'] ?? '' ) );
// The binding still does its job: a copied database on another site stays locked.
$HOME   = 'https://staging.mysite.com';
$SERVED = 'https://staging.mysite.com';
$OPTS   = array( 'signet_my-plugin' => array( 'key' => 'AERY-11111-22222-33333', 'license' => $genuine ) );
check( 'a copy on another site stays locked', null === make( '1.2.0', $our_pub )->license() );
$HOME   = 'https://mysite.com';
$SERVED = 'https://mysite.com';
$OPTS   = array();

echo "\nverified-row cache — the signature is skipped only for a row this site already checked\n";
$row = function ( $lic, $mac = null ) {
	$o = array( 'signet_my-plugin' => array( 'key' => 'AERY-11111-22222-33333', 'license' => $lic ) );
	if ( null !== $mac ) {
		$o['signet_my-plugin_mac'] = $mac;  // its own option since 1.3.19
	}
	return $o;
};
// No AUTH_KEY yet: no cache, every read verifies in full, nothing extra stored.
$OPTS = $row( $genuine );
check( 'without salts a genuine row still unlocks', null !== make( '1.2.0', $our_pub )->license() );
check( 'and no checksum is stored', ! isset( $OPTS['signet_my-plugin_mac'] ) );
define( 'AUTH_KEY', str_repeat( 'k', 64 ) );
define( 'SECURE_AUTH_SALT', str_repeat( 's', 64 ) );
$mac_of = function ( $lic ) use ( $our_pub ) {
	return hash_hmac( 'sha256', 'signet-license|' . $our_pub . '|' . json_encode( $lic ), AUTH_KEY . SECURE_AUTH_SALT );
};
$OPTS   = $row( $genuine );
$before = $OPTS['signet_my-plugin'];
check( 'a genuine row unlocks on its first read', null !== make( '1.2.0', $our_pub )->license() );
check( 'and gets its checksum', $mac_of( $genuine ) === ( $OPTS['signet_my-plugin_mac'] ?? '' ) );
// 1.3.17 wrote the whole row back from a read, which could undo an activation or a
// deactivation that landed meanwhile. A read now never writes the licence row.
check( 'a read never rewrites the licence row', $before === $OPTS['signet_my-plugin'] );
check( 'the next request unlocks from the checksum', null !== make( '1.2.0', $our_pub )->license() );
// Proof the cache path is taken: a row whose signature fails unlocks when its
// checksum matches, which only someone holding wp-config.php's salts can make.
$OPTS = $row( $forged, $mac_of( $forged ) );
check( 'a matching checksum stands in for the signature', null !== make( '1.2.0', $our_pub )->license() );
$OPTS = $row( $forged, $mac_of( $genuine ) );
check( 'a forged row with a copied checksum stays locked', null === make( '1.2.0', $our_pub )->license() );
check( 'and nothing is rewritten', $mac_of( $genuine ) === $OPTS['signet_my-plugin_mac'] );
$edited = $genuine;
$edited['payload']['exp'] = 4102444801;
$OPTS = $row( $edited, $mac_of( $genuine ) );
check( 'an edited row is verified in full and stays locked', null === make( '1.2.0', $our_pub )->license() );
$OPTS = $row( $genuine, str_repeat( '0', 64 ) );
check( 'a stale checksum on a genuine row is replaced', null !== make( '1.2.0', $our_pub )->license()
	&& $mac_of( $genuine ) === $OPTS['signet_my-plugin_mac'] );
$HOME   = 'https://staging.mysite.com';
$SERVED = 'https://staging.mysite.com';
$OPTS   = $row( $genuine, $mac_of( $genuine ) );
check( 'the checksum does not skip the site binding', null === make( '1.2.0', $our_pub )->license() );
$OPTS = $row( $genuine );
make( '1.2.0', $our_pub )->license();
check( "another site's genuine row gets no checksum", ! isset( $OPTS['signet_my-plugin_mac'] ) );
$HOME   = 'https://mysite.com';
$SERVED = 'https://mysite.com';
// The server signs afresh on every re-check; the answer revalidate() just verified is
// remembered, so the next page view does not verify it again.
$resigned = $sign_payload( array( 'exp' => 4102444800, 'instance' => 'mysite.com', 'product' => 'my-plugin', 'issued_at' => 2 ), $ours );
$OPTS     = $row( $genuine, $mac_of( $genuine ) );
$http( 200, json_encode( array( 'status' => 'ok', 'license' => $resigned ) ) );
make( '1.2.0', $our_pub )->revalidate();
check( 'revalidate remembers the re-signed licence', $mac_of( $resigned ) === ( $OPTS['signet_my-plugin_mac'] ?? '' )
	&& ! isset( $OPTS['signet_my-plugin']['mac'] ) );
$OPTS = array();
$http( 200, json_encode( array( 'license' => $genuine ) ) );
make( '1.2.0', $our_pub )->activate( 'AERY-11111-22222-33333' );
check( 'activate remembers the licence it verified', $mac_of( $genuine ) === ( $OPTS['signet_my-plugin_mac'] ?? '' ) );
$http( 200, '{}' );
make( '1.2.0', $our_pub )->deactivate();
check( 'deactivate removes the checksum too', ! isset( $OPTS['signet_my-plugin_mac'] ) && ! isset( $OPTS['signet_my-plugin'] ) );
// A client built without 'version' (an uninstall routine) deactivates without a warning.
$warned = false;
set_error_handler( function () use ( &$warned ) { $warned = true; return true; } );
( new Signet_Client( array( 'product' => 'my-plugin', 'server' => 'https://s.test', 'public_key' => $our_pub, 'settings_page' => false ) ) )->deactivate();
restore_error_handler();
check( 'deactivate works on a client built without a version', ! $warned );
// A key whose licence dropped still asks for the package, so the update screen shows
// the server's reason instead of WordPress's bare "Download failed."
$OPTS     = array( 'signet_my-plugin' => array( 'key' => 'AERY-11111-22222-33333' ) );
$DL       = array( array( 'response' => array( 'code' => 403 ), 'headers' => array(), 'body' => json_encode( array( 'detail' => 'License expired' ) ) ) );
$DL_CALLS = array();
$got      = make( '1.2.0', $our_pub )->download_package( false, 'https://s.test/v1/update/download?product=my-plugin&instance=mysite.com', null );
check( 'a dropped licence still downloads with its key', 'AERY-11111-22222-33333' === ( $DL_CALLS[0][1]['X-License-Key'] ?? '' ) );
check( "and shows the server's reason", is_wp_error( $got ) && 'License expired' === $got->get_error_data() );
$OPTS = array();

echo "\nsettings page with a stored key — masked, never in full\n";
$OPTS = $row( $genuine );
$p    = make( '1.2.0', $our_pub );
ob_start();
$p->render_settings_page();
$html = ob_get_clean();
check( 'active: the full key is nowhere on the page', ! str_contains( $html, 'AERY-11111-22222-33333' ) );
check( 'active: the masked key is shown', str_contains( $html, esc_html( $p->masked_key() ) ) && '' !== $p->masked_key() );
check( 'active: a Refresh button', str_contains( $html, 'value="refresh"' ) );
$p->active = false;  // expired or invalid here: the activate form shows
ob_start();
$p->render_settings_page();
$html = ob_get_clean();
check( 'inactive: the box does not hold the full key', ! str_contains( $html, 'AERY-11111-22222-33333' ) && str_contains( $html, 'value=""' ) );
$_POST  = array( 'signet_action' => 'activate', 'signet_key' => '', 'signet_email' => '' );
$POSTED = array();
$answer( array( 'license' => $genuine ) );
ob_start();
make( '1.2.0', $our_pub )->render_settings_page();
ob_end_clean();
check( 'an empty box activates the stored key', 'AERY-11111-22222-33333' === ( end( $POSTED )['license_key'] ?? '' ) );
$_POST = array( 'signet_action' => 'refresh' );
$answer( array( 'status' => 'ok', 'license' => $genuine ) );
ob_start();
make( '1.2.0', $our_pub )->render_settings_page();
$html = ob_get_clean();
check( 'Refresh reports a confirmed check', str_contains( $html, 'Checked with the license server' ) );
$HTTP = new WP_Error( 'http_request_failed', 'timed out' );
ob_start();
make( '1.2.0', $our_pub )->render_settings_page();
$html = ob_get_clean();
check( 'Refresh says so when the server is unreachable', str_contains( $html, 'no clear answer' ) );
$_POST = array();
$OPTS  = array();

echo "\nmultisite — updates follow a licensed site, not only the main one\n";
function is_multisite() { return ! empty( $GLOBALS['MULTI'] ); }
function get_current_blog_id() { return $GLOBALS['BLOG'] ?? 1; }
function get_sites( $a = array() ) { $GLOBALS['SITES_ARGS'] = $a; return array_keys( $GLOBALS['BLOGS'] ); }
function switch_to_blog( $id ) {
	global $OPTS, $HOME, $SERVED, $BLOGS, $STACK, $BLOG;
	$BLOGS[ $BLOG ] = array( $OPTS, $HOME );
	$STACK[]        = $BLOG;
	$BLOG           = $id;
	list( $OPTS, $HOME ) = $BLOGS[ $id ];
	$SERVED = $HOME;
	return true;
}
function restore_current_blog() {
	global $OPTS, $HOME, $SERVED, $BLOGS, $STACK, $BLOG;
	$BLOGS[ $BLOG ] = array( $OPTS, $HOME );
	$BLOG           = array_pop( $STACK );
	list( $OPTS, $HOME ) = $BLOGS[ $BLOG ];
	$SERVED = $HOME;
	return true;
}
$shop  = $sign_payload( array( 'exp' => 4102444800, 'instance' => 'shop.mysite.com', 'product' => 'my-plugin' ), $ours );
$MULTI = true;
$BLOG  = 1;
$STACK = array();
$BLOGS = array(
	1 => array( array(), 'https://mysite.com' ),  // the main site holds no licence
	2 => array( array( 'signet_my-plugin' => array( 'key' => 'AERY-SHOP1-22222-33333', 'license' => $shop ) ), 'https://shop.mysite.com' ),
);
list( $OPTS, $HOME ) = $BLOGS[1];
$SERVED    = $HOME;
$TRANS     = array();
$GOT       = array();
$GOT_H     = array();
$HTTP      = array( 'response' => array( 'code' => 200 ), 'body' => json_encode( array( 'latest' => '1.3.0', 'changelog' => '' ) ) );
$p         = make( '1.2.0', $our_pub );
$p->active = null;
$f         = 'my-plugin/my-plugin.php';
$t         = $p->inject_update( (object) array( 'response' => array(), 'no_update' => array() ) );
check( 'unlicensed main site, licensed subsite -> offered', isset( $t->response[ $f ] ) );
check( "and asks with the subsite's key and seat", 1 === count( $GOT ) && str_contains( $GOT[0], 'instance=shop.mysite.com' )
	&& 'AERY-SHOP1-22222-33333' === ( $GOT_H[0]['X-License-Key'] ?? '' ) );
check( 'and is back on the main site after', 1 === $BLOG && 'https://mysite.com' === $HOME && array() === $OPTS );
$pkg      = $t->response[ $f ]->package ?? '';
$DL       = array( array( 'response' => array( 'code' => 200 ), 'headers' => array(), 'body' => 'zip' ) );
$DL_CALLS = array();
$p->download_package( false, $pkg, null );
check( "the download carries the subsite's key", str_contains( $pkg, 'instance=shop.mysite.com' )
	&& 'AERY-SHOP1-22222-33333' === ( $DL_CALLS[0][1]['X-License-Key'] ?? '' ) );
check( 'archived, spam and deleted sites are left out', 0 === ( $SITES_ARGS['archived'] ?? null )
	&& 0 === ( $SITES_ARGS['spam'] ?? null ) && 0 === ( $SITES_ARGS['deleted'] ?? null ) );
// A package URL cached for another seat: the download names the seat of the key it sends.
$DL       = array( array( 'response' => array( 'code' => 200 ), 'headers' => array(), 'body' => 'zip' ) );
$DL_CALLS = array();
$p->download_package( false, str_replace( 'instance=shop.mysite.com', 'instance=gone.mysite.com', $pkg ), null );
check( 'a stale seat in the package URL is replaced', str_contains( $DL_CALLS[0][0], 'instance=shop.mysite.com' )
	&& ! str_contains( $DL_CALLS[0][0], 'gone.mysite.com' ) );
// Two licensed subsites: the one whose updates ended loses to one that still gets them.
$old   = $sign_payload( array( 'exp' => 4102444800, 'instance' => 'old.mysite.com', 'product' => 'my-plugin', 'updates_until' => 946684800 ), $ours );
$BLOGS = array(
	1 => array( array(), 'https://mysite.com' ),
	2 => array( array( 'signet_my-plugin' => array( 'key' => 'AERY-OLD11-22222-33333', 'license' => $old ) ), 'https://old.mysite.com' ),
	3 => array( array( 'signet_my-plugin' => array( 'key' => 'AERY-SHOP1-22222-33333', 'license' => $shop ) ), 'https://shop.mysite.com' ),
);
$TRANS     = array();
$GOT       = array();
$GOT_H     = array();
$q         = make( '1.2.0', $our_pub );
$q->active = null;
$q->inject_update( (object) array( 'response' => array(), 'no_update' => array() ) );
check( 'a licence that still gets updates wins over one whose updates ended',
	'AERY-SHOP1-22222-33333' === ( $GOT_H[0]['X-License-Key'] ?? '' ) && 1 === $BLOG );
// Deactivating clears the network-wide update answer.
$TRANS = array( 'signet_upd_my-plugin_1.2.0' => 0 );
$OPTS  = array( 'signet_my-plugin' => array( 'key' => 'AERY-11111-22222-33333' ) );
$HTTP  = array( 'response' => array( 'code' => 200 ), 'body' => '{}' );
make( '1.2.0', $our_pub )->deactivate();
check( 'deactivate clears the cached update answer', ! isset( $TRANS['signet_upd_my-plugin_1.2.0'] ) );
$OPTS  = array();
$BLOGS[2][0] = array();
$BLOGS[3][0] = array();  // no site licensed anywhere: nothing offered
$TRANS       = array();
$q           = make( '1.2.0', $our_pub );
$q->active   = null;
$t           = $q->inject_update( (object) array( 'response' => array(), 'no_update' => array() ) );
check( 'no licensed site in the network -> not offered', ! isset( $t->response[ $f ] ) && ! isset( $t->no_update[ $f ] ) );
$MULTI  = false;
$OPTS   = array();
$TRANS  = array();
$HOME   = 'https://mysite.com';
$SERVED = 'https://mysite.com';

echo "\ntranslation — a variable domain is invisible to extraction\n";
$src = file_get_contents( __DIR__ . '/../class-signet-client.php' );
// WP-CLI and xgettext only see literal domains. When this was
// $this->cfg['text_domain'], the generated POT contained none of these strings
// and the tool reported success — translated in the source, untranslatable in
// practice, and worse than untranslated because it looks finished.
check( 'no translation call takes a variable domain',
	! preg_match( '/__\([^)]*,\s*\$/', $src ) );
check( 'placeholder domain present for substitution',
	str_contains( $src, "'signet-sdk'" ) );

echo "\n" . ( $failures ? "FAILED ({$failures})\n" : "all checks passed\n" );
exit( $failures ? 1 : 0 );
